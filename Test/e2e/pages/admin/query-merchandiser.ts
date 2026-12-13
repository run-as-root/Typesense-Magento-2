import { type Page, type Locator } from '@playwright/test';

export class QueryMerchandiserPage {
  readonly page: Page;
  readonly dataGrid: Locator;
  readonly addButton: Locator;
  readonly queryInput: Locator;
  readonly pinSearch: Locator;
  readonly hideSearch: Locator;
  readonly saveButton: Locator;
  readonly deleteButton: Locator;

  constructor(page: Page) {
    this.page = page;
    this.dataGrid = page.locator('.admin__data-grid-outer-wrap[data-bind*="typesense_query_merchandiser_listing"]');
    this.addButton = page.locator('button:has-text("Add New"), #add');
    this.queryInput = page.locator('input[name="query"]:visible');
    this.pinSearch = page.locator('#qm-include-search');
    this.hideSearch = page.locator('#qm-exclude-search');
    this.saveButton = page.locator('#save');
    this.deleteButton = page.locator('#delete');
  }

  async gotoListing() {
    // No leading slash: see playwright.config.ts's ADMIN_URL comment — a leading slash would
    // resolve against the origin, discarding the "/backend/" prefix and 404ing on the storefront.
    await this.page.goto('typesense/querymerchandiser/index', { waitUntil: 'domcontentloaded' });
  }

  async gotoEdit(id: number) {
    await this.page.goto(`typesense/querymerchandiser/edit/id/${id}`, { waitUntil: 'domcontentloaded' });
  }
}
