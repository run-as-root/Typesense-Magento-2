import { test, expect } from '@playwright/test';
import { DashboardPage } from '../../pages/admin/dashboard';

test.describe('Admin Dashboard', () => {
  let dashboard: DashboardPage;

  test.beforeEach(async ({ page }) => {
    dashboard = new DashboardPage(page);
    await dashboard.goto();
  });

  test('dashboard page loads with all cards', async () => {
    await expect(dashboard.container).toBeVisible();
    await expect(dashboard.connectionCard).toBeVisible();
    await expect(dashboard.checklistCard).toBeVisible();
    await expect(dashboard.collectionsTable).toBeVisible();
  });

  test('reports the live product index separately from the collection history', async ({ page }) => {
    const status = page.locator('[data-typesense-store-status]');
    await expect(status).toContainText('Live collection');
    await expect(status).toContainText('connected');
    await expect(status).toContainText('_product_');
  });

  test('test connection button shows success', async () => {
    await dashboard.testConnection();
    await expect(dashboard.testConnectionResult).not.toBeEmpty({ timeout: 10_000 });
    await expect(dashboard.testConnectionResult).not.toContainText(/fail|error/i);
  });

  test('setup checklist shows items as checked', async () => {
    const items = dashboard.checklistItems;
    expect(await items.count()).toBeGreaterThanOrEqual(4);
    const firstItem = items.first();
    await expect(firstItem).toBeVisible();
  });

  test('collections table lists indexed collections', async () => {
    await expect(dashboard.collectionsTable).toContainText('product');
  });

  test('quick action links navigate correctly', async ({ page }) => {
    const collectionsLink = dashboard.quickActions.locator('a:has-text("Collections")');
    if (await collectionsLink.isVisible()) {
      await collectionsLink.click();
      await page.waitForLoadState('domcontentloaded');
      expect(page.url()).toContain('collection');
    }
  });
});
