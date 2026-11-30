import { type Page, type Locator } from '@playwright/test';

export class CollectionsPage {
  readonly page: Page;
  readonly container: Locator;
  readonly collectionRows: Locator;
  readonly emptyState: Locator;

  constructor(page: Page) {
    this.page = page;
    this.container = page.locator('.ts-collections');
    this.collectionRows = page.locator('table.data-grid tbody tr');
    this.emptyState = page.locator('.message-notice');
  }

  async goto() {
    // No leading slash: see playwright.config.ts's ADMIN_URL comment — a leading slash would
    // resolve against the origin, discarding the "/backend/" prefix and 404ing on the storefront.
    await this.page.goto('typesense/collection/index', { waitUntil: 'domcontentloaded' });
  }

  getRow(collectionName: string) {
    // A zero-downtime reindex keeps the previous version, so several rows can match.
    return this.collectionRows.filter({ hasText: collectionName }).first();
  }

  async viewCollection(name: string) {
    const row = this.getRow(name);
    await row.locator('a:has-text("View")').click();
  }

  async deleteCollection(name: string) {
    const row = this.getRow(name);
    await row.locator('button:has-text("Delete"), a:has-text("Delete")').click();
  }
}
