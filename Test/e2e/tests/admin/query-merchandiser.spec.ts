import { test, expect } from '@playwright/test';
import { QueryMerchandiserPage } from '../../pages/admin/query-merchandiser';

test('a merchant can pin and hide products, reopen the saved rule and delete it', async ({ page, request }) => {
  const merchandiser = new QueryMerchandiserPage(page);
  const host = process.env.TYPESENSE_SEARCH_URL || 'https://typesense.mage-os-typesense.test';
  const collection = process.env.TYPESENSE_PRODUCT_COLLECTION || 'rar_product_default';
  const key = process.env.TYPESENSE_SEARCH_API_KEY;
  if (!key) throw new Error('Set TYPESENSE_SEARCH_API_KEY for the indexed test catalog.');
  const response = await request.get(`${host}/collections/${collection}/documents/search`, {
    headers: { 'X-TYPESENSE-API-KEY': key },
    params: { q: '*', query_by: 'name', per_page: 2, include_fields: 'id,sku' },
  });
  expect(response.ok()).toBe(true);
  const { hits } = await response.json();
  expect(hits.length, 'index at least two products for query merchandising').toBe(2);

  await merchandiser.gotoListing();
  await expect(merchandiser.dataGrid).toBeVisible();
  await merchandiser.addButton.click();
  const query = `test-e2e-${Date.now()}`;
  await expect(merchandiser.pinSearch).toBeVisible();
  await merchandiser.queryInput.fill(query);
  await merchandiser.queryInput.blur();
  await expect(page.locator('select[name="match_type"]')).toHaveValue('exact');
  await page.locator('input[name="is_active"] + label').click();
  const pin = hits[0].document;
  const hide = hits[1].document;
  const pinned = page.locator(`#qm-includes-list [data-product-id="${pin.id}"].merchandiser-product`);
  const hidden = page.locator(`#qm-excludes-list [data-product-id="${hide.id}"].merchandiser-product`);
  await merchandiser.pinSearch.fill(pin.sku);
  await page.locator(`#qm-include-search-results [data-product-id="${pin.id}"]`).click();
  await expect(pinned).toBeVisible();
  await merchandiser.hideSearch.fill(hide.sku);
  await page.locator(`#qm-exclude-search-results [data-product-id="${hide.id}"]`).click();
  await expect(hidden).toBeVisible();

  await expect(merchandiser.queryInput).toHaveValue(query);
  await merchandiser.saveButton.click();
  await expect(page.locator('.message-success').first()).toContainText('has been saved');
  await page.reload();
  await expect(merchandiser.queryInput).toHaveValue(query);
  await expect(pinned.locator('.merchandiser-position')).toHaveText('1');
  await expect(pinned).toContainText(pin.sku);
  await expect(hidden).toContainText(hide.sku);

  await merchandiser.deleteButton.click();
  const deletion = page.waitForRequest(req => req.method() === 'POST' && req.url().includes('querymerchandiser/delete'));
  await page.locator('.modal-popup._show .action-accept').click();
  await deletion;
  await expect(page.locator('.message-success').first()).toContainText('has been deleted');
  await expect(merchandiser.dataGrid).toBeVisible();
  await expect(merchandiser.dataGrid).not.toContainText(query);
});
