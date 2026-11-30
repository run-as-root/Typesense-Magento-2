import { type Page, type Locator } from '@playwright/test';

export class ConfigPage {
  readonly page: Page;

  constructor(page: Page) {
    this.page = page;
  }

  async goto() {
    // No leading slash: see playwright.config.ts's ADMIN_URL comment — a leading slash would
    // resolve against the origin, discarding the "/backend/" prefix and 404ing on the storefront.
    // "admin" is the route's front name inside the admin area, not part of ADMIN_URL.
    await this.page.goto('admin/system_config/edit/section/run_as_root_typesense/', { waitUntil: 'domcontentloaded' });
  }

  group(id: string) {
    return this.page.locator(`#run_as_root_typesense_${id}`);
  }

  groupHeader(id: string) {
    return this.page.locator(`#run_as_root_typesense_${id}-head`);
  }

  field(groupId: string, fieldId: string) {
    return this.page.locator(`#run_as_root_typesense_${groupId}_${fieldId}`);
  }

  async openGroup(id: string) {
    // Magento remembers per admin user which groups are open and marks an open one on its header.
    const header = this.groupHeader(id);
    const isOpen = await header.evaluate((element) => element.classList.contains('open'));
    if (!isOpen) {
      await header.click();
    }
    await this.group(id).waitFor({ state: 'visible' });
  }

  async save() {
    // Saving posts the form and redirects back: wait for that navigation, not for the current page.
    await Promise.all([
      this.page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      this.page.locator('#save').click(),
    ]);
  }
}
