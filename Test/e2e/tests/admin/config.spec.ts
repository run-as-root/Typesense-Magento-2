import { test, expect } from '@playwright/test';
import { ConfigPage } from '../../pages/admin/config';

test.describe('Admin Configuration', () => {
  let config: ConfigPage;

  test.beforeEach(async ({ page }) => {
    config = new ConfigPage(page);
    await config.goto();
  });

  test('config page loads with all groups', async () => {
    await expect(config.groupHeader('general')).toHaveText(/General Settings/);
    await expect(config.groupHeader('indexing')).toHaveText(/Indexing/);
    await expect(config.groupHeader('search')).toHaveText(/Search/);
    await expect(config.groupHeader('instant_search')).toHaveText(/Instant Search/);
    await expect(config.groupHeader('autocomplete')).toHaveText(/Autocomplete/);
    await expect(config.groupHeader('merchandising')).toHaveText(/Merchandising/);
    await expect(config.groupHeader('conversational_search')).toHaveText(/Conversational Search/);
    await expect(config.groupHeader('recommendations')).toHaveText(/Product Recommendations/);
  });

  test('general settings group has expected fields', async () => {
    await config.openGroup('general');
    await expect(config.field('general', 'enabled')).toBeVisible();
    await expect(config.field('general', 'host')).toBeVisible();
    await expect(config.field('general', 'port')).toBeVisible();
    await expect(config.field('general', 'search_only_api_key')).toBeVisible();
    await expect(config.field('general', 'hide_prices_for_groups')).toBeVisible();
  });

  test('search checks and the blocking policy can be configured independently', async () => {
    await config.openGroup('search');
    await expect(config.field('search', 'ranking_checks')).toBeVisible();
    await expect(config.field('search', 'block_on_ranking_failure')).toBeVisible();
  });

  test('indexing group has additional attributes multiselect', async () => {
    await config.openGroup('indexing');
    await expect(config.field('indexing', 'additional_attributes')).toBeVisible();
    const field = config.field('indexing', 'additional_attributes');
    const tagName = await field.evaluate(el => el.tagName.toLowerCase());
    expect(tagName).toBe('select');
  });

  test('instant search group has tile attributes, sort options, facet filters', async () => {
    await config.openGroup('instant_search');
    await expect(config.field('instant_search', 'tile_attributes')).toBeVisible();
    await expect(config.field('instant_search', 'sort_options')).toBeVisible();
    await expect(config.field('instant_search', 'facet_filters')).toBeVisible();
  });

  test('recommendations group has enable toggle and limit', async () => {
    await config.openGroup('recommendations');
    await expect(config.field('recommendations', 'enabled')).toBeVisible();
    // The limit only shows while recommendations are enabled.
    await expect(config.field('recommendations', 'limit')).toBeAttached();
  });

  test('saving config persists values', async ({ page }) => {
    await config.openGroup('indexing');
    const batchSize = config.field('indexing', 'batch_size');
    const original = await batchSize.inputValue();
    const changed = original === '150' ? '160' : '150';

    // A value inherited from the default scope is disabled until "Use system value" is unticked.
    const inherit = page.locator('#run_as_root_typesense_indexing_batch_size_inherit');
    if ((await inherit.count()) > 0 && (await inherit.isChecked())) {
      await inherit.uncheck();
    }
    await batchSize.fill(changed);
    await config.save();

    await expect(page.locator('.message-success').first()).toBeVisible({ timeout: 30_000 });

    await config.goto();
    await config.openGroup('indexing');
    await expect(batchSize).toHaveValue(changed);

    await batchSize.fill(original);
    await config.save();
    await expect(page.locator('.message-success').first()).toBeVisible({ timeout: 30_000 });
  });
});
