import { test, expect } from '@playwright/test';
import { SynonymsPage } from '../../pages/admin/synonyms';

test.describe('Admin Synonyms', () => {
  let synonyms: SynonymsPage;

  test('synonym page loads with collection selector', async ({ page }) => {
    synonyms = new SynonymsPage(page);
    await synonyms.goto();
    await synonyms.collectionSection.click();
    await expect(synonyms.collectionSelector).toBeVisible();
  });

  test('selecting the product collection shows its synonyms or the empty state', async ({ page }) => {
    synonyms = new SynonymsPage(page);
    const productCollection = 'rar_product_default';
    await synonyms.goto(productCollection);
    await expect(synonyms.synonymRows.first().or(synonyms.emptyState.first())).toBeVisible({ timeout: 5000 });
  });

  test('add multi-way synonym and verify it appears', async ({ page }) => {
    synonyms = new SynonymsPage(page);
    const productCollection = 'rar_product_default';
    await synonyms.goto(productCollection);

    await synonyms.addMultiWaySynonym('hoodie, sweatshirt, pullover');
    await page.waitForTimeout(1000);

    await synonyms.goto(productCollection);
    await expect(synonyms.synonymRows.filter({ hasText: 'hoodie' }).first()).toBeVisible({ timeout: 5000 });
  });

  test('add one-way synonym and verify root word displayed', async ({ page }) => {
    synonyms = new SynonymsPage(page);
    const productCollection = 'rar_product_default';
    await synonyms.goto(productCollection);

    await synonyms.addOneWaySynonym('blazer', 'sport coat, suit jacket');
    await page.waitForTimeout(1000);

    await synonyms.goto(productCollection);
    await expect(synonyms.synonymRows.filter({ hasText: 'blazer' }).first()).toBeVisible({ timeout: 5000 });
  });

  test('delete synonym and verify removal', async ({ page }) => {
    synonyms = new SynonymsPage(page);
    const productCollection = 'rar_product_default';

    await synonyms.goto(productCollection);
    await synonyms.addMultiWaySynonym('testdelete1, testdelete2');
    await page.waitForTimeout(1000);

    await synonyms.goto(productCollection);
    const rows = synonyms.synonymRows.filter({ hasText: 'testdelete1' });
    await expect(rows.first()).toBeVisible({ timeout: 5000 });
    page.on('dialog', dialog => dialog.accept());
    // Earlier runs may have left copies behind: delete until none is left.
    for (let remaining = await rows.count(); remaining > 0; remaining = await rows.count()) {
      await rows.first().locator('.ts-synonym-delete').click();
      await page.waitForLoadState('domcontentloaded');
      await expect(rows).toHaveCount(remaining - 1);
    }
    await synonyms.goto(productCollection);
    await expect(rows).toHaveCount(0);
  });

  test('a shared synonym can be added, edited and deleted', async ({ page }) => {
    synonyms = new SynonymsPage(page);
    const word = `shared${Date.now()}`;
    const row = synonyms.sharedRows.filter({ hasText: word });

    await synonyms.goto();
    await synonyms.saveSharedSynonym(`${word}, pullover`, ['default:0']);
    await expect(row).toContainText('All Store Views');

    await row.getByRole('link', { name: 'Edit' }).click();
    await expect(synonyms.sharedWordsInput).toHaveValue(`${word}, pullover`);
    await synonyms.saveSharedSynonym(`${word}, sweater`, ['websites:1']);
    await expect(row).toContainText('sweater');
    await expect(row).toContainText('Website:');

    page.on('dialog', dialog => dialog.accept());
    await row.locator('.ts-synonym-delete').click();
    await expect(row).toHaveCount(0);
  });
});
