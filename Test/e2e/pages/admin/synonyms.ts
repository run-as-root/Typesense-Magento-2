import { type Page, type Locator } from '@playwright/test';

export class SynonymsPage {
  readonly page: Page;
  readonly collectionSection: Locator;
  readonly collectionSelector: Locator;
  readonly synonymRows: Locator;
  readonly typeSelector: Locator;
  readonly synonymsInput: Locator;
  readonly rootInput: Locator;
  readonly submitButton: Locator;
  readonly emptyState: Locator;
  readonly sharedRows: Locator;
  readonly sharedWordsInput: Locator;
  readonly sharedForm: Locator;

  constructor(page: Page) {
    this.page = page;
    this.collectionSection = page.locator('.ts-collection-summary');
    this.collectionSelector = page.locator('#collection-select');
    this.synonymRows = page.locator('.ts-synonym-row');
    this.typeSelector = page.locator('#synonym-type');
    this.synonymsInput = page.locator('#synonym-words');
    this.rootInput = page.locator('#synonym-root');
    this.submitButton = page.locator('#add-synonym-form button[type="submit"]');
    this.emptyState = page.locator('.ts-empty');
    this.sharedRows = page.locator('.ts-shared-synonyms .ts-synonym-row');
    this.sharedWordsInput = page.locator('#shared-synonym-words');
    this.sharedForm = page.locator('#shared-synonym-form');
  }

  async goto(collection?: string) {
    // No leading slash: see playwright.config.ts's ADMIN_URL comment — a leading slash would
    // resolve against the origin, discarding the "/backend/" prefix and 404ing on the storefront.
    const url = collection
      ? `typesense/synonym/index?collection=${encodeURIComponent(collection)}`
      : 'typesense/synonym/index';
    await this.page.goto(url, { waitUntil: 'domcontentloaded' });
  }

  async selectCollection(name: string) {
    await this.collectionSelector.selectOption({ label: name });
    await this.page.waitForTimeout(1000);
  }

  async addMultiWaySynonym(words: string) {
    await this.typeSelector.selectOption('multi');
    await this.synonymsInput.fill(words);
    await this.submitButton.click();
    await this.page.waitForTimeout(1000);
  }

  async addOneWaySynonym(root: string, words: string) {
    await this.typeSelector.selectOption('one-way');
    await this.rootInput.fill(root);
    await this.synonymsInput.fill(words);
    await this.submitButton.click();
    await this.page.waitForTimeout(1000);
  }

  async deleteSynonym(index: number) {
    const row = this.synonymRows.nth(index);
    await row.locator('button:has-text("Delete")').click();
    await this.page.waitForTimeout(1000);
  }

  async saveSharedSynonym(words: string, scopes: string[]) {
    await this.sharedWordsInput.fill(words);
    await this.sharedForm.locator('#shared-synonym-scopes').selectOption(scopes);
    await this.sharedForm.locator('button[type="submit"]').click();
    await this.page.waitForLoadState('domcontentloaded');
  }
}
