import { test, expect } from '@playwright/test';

for (const path of ['/catalogsearch/result/?q=bag&page=2', '/gear/bags.html?page=2']) {
  for (const width of [1440, 390]) {
    test(`retry restores the listing at ${path} on a ${width}px screen`, async ({ page }) => {
      await page.setViewportSize({ width, height: width === 390 ? 844 : 900 });
      const attempts: Array<{ q: string; filter_by: string; sort_by: string; page: number }> = [];
      page.on('request', request => {
        if (request.method() === 'POST' && request.url().includes('/multi_search')) {
          const { q, filter_by, sort_by, page } = request.postDataJSON().searches[0];
          attempts.push({ q, filter_by, sort_by, page });
        }
      });
      let unavailable = true;
      await page.route('**/multi_search*', route => unavailable
        ? route.fulfill({
            status: 200,
            headers: { 'Access-Control-Allow-Origin': '*' },
            json: { results: [{ code: 503, error: 'Temporary outage' }] },
          })
        : route.continue());
      await page.goto(path + '&price=1-99999&sort=price%3Aasc');
      const retry = page.getByRole('button', { name: 'Retry search' });
      await expect(retry).toBeVisible();
      const url = page.url();
      await retry.focus();
      await retry.press('Enter');
      await expect(retry).toBeEnabled();
      unavailable = false;
      await retry.click();
      await expect(page.locator('a.typesense-tile-name').first()).toBeVisible();
      await expect(retry).toBeHidden();
      expect(page.url()).toBe(url);
      expect(attempts[0].filter_by).toContain('price:[');
      expect(attempts[0].sort_by).toContain('price:asc');
      expect(attempts).toEqual([attempts[0], attempts[0], attempts[0]]);
      expect(new URL(url).searchParams.get('page')).toBe('2');
    });
  }
}

test('manual retry loads the search client again immediately after a failed download', async ({ page }) => {
  let downloads = 0;
  await page.route('**/typesense.min.js', route => ++downloads === 1 ? route.abort() : route.continue());
  await page.goto('/catalogsearch/result/?q=bag');
  const retry = page.getByRole('button', { name: 'Retry search' });
  await expect(retry).toBeVisible();
  expect(downloads).toBe(1);
  await retry.click();
  await expect(page.locator('a.typesense-tile-name').first()).toBeVisible();
  expect(downloads).toBe(2);
  await expect(retry).toBeHidden();
});
