import { type Page, type Locator } from '@playwright/test';

export class DashboardPage {
  readonly page: Page;
  readonly container: Locator;
  readonly statusBar: Locator;
  readonly testConnectionButton: Locator;
  readonly connectionCard: Locator;
  readonly checklistCard: Locator;
  readonly checklistItems: Locator;
  readonly collectionsTable: Locator;
  readonly quickActions: Locator;
  readonly testConnectionResult: Locator;

  constructor(page: Page) {
    this.page = page;
    this.container = page.locator('.ts-dashboard');
    this.statusBar = page.locator('.ts-status-bar');
    this.testConnectionButton = page.locator('#typesense-test-connection');
    this.testConnectionResult = page.locator('#typesense-test-connection-result');
    // Match on the card header: other cards mention "Connection" in their body too.
    const card = (title: string) =>
      page.locator('.ts-card').filter({ has: page.locator('.ts-card-header', { hasText: title }) });
    this.connectionCard = card('Connection');
    this.checklistCard = card('Checklist');
    this.checklistItems = page.locator('.ts-checklist li');
    this.collectionsTable = page.locator('.ts-collections-table');
    this.quickActions = card('Quick Actions');
  }

  async goto() {
    // No leading slash: see playwright.config.ts's ADMIN_URL comment — a leading slash would
    // resolve against the origin, discarding the "/backend/" prefix and 404ing on the storefront.
    await this.page.goto('typesense/dashboard/index', { waitUntil: 'domcontentloaded' });
  }

  async testConnection() {
    await this.testConnectionButton.click();
  }
}
