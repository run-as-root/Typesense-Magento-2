# Typesense for Magento 2 & Mage-OS

<p>
  <picture>
    <source media="(prefers-reduced-motion: no-preference)" srcset="docs/images/typesense-hero.svg">
    <img src="docs/images/typesense-hero.png" alt="run_as_root Typesense search showing a backpack in the product results" width="1280">
  </picture>
</p>

[![Check Extension](https://github.com/run-as-root/Typesense-Magento-2/actions/workflows/ci.yml/badge.svg)](https://github.com/run-as-root/Typesense-Magento-2/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/run-as-root/magento2-typesense?label=Packagist)](https://packagist.org/packages/run-as-root/magento2-typesense)

Search products, categories and CMS pages from one Hyvä search box. Merchants can pin products for a query, build rule-based categories and tune ranking in the Magento Admin.

Magento indexes each store view separately. The browser queries [Typesense](https://typesense.org/) directly for autocomplete, search results and optional category listings. By default, shoppers keep searching the current catalog until its replacement is ready.

[Install](#installation) · [Upgrade](#upgrading) · [Documentation](#documentation) · [Screenshots](#screenshots) · [Contribute](#contributing)

## Requirements

- **PHP 8.3+** and **Magento Open Source 2.4.7+** or a compatible **Mage-OS** release, with or without Magento Inventory (MSI). [CI](.github/workflows/ci.yml) covers Magento 2.4.7-p10 and 2.4.8-p5, plus Mage-OS 4.1.0 installations with Typesense 29, with and without MSI.
- **Hyvä 1.3+** for the Alpine.js storefront components.
- **Typesense 27+** for catalog search. For the default setup, use **Typesense 29.x** with [search analytics](docs/indexing.md#search-suggestions). If your server lacks the 29.x analytics API, turn off **Enable Search Suggestions** before the first reindex.

Keep Magento’s catalog search service configured. Magento still uses its native indexes alongside the Typesense collections.

## Installation

Run these commands from the Magento project root. [The module](https://packagist.org/packages/run-as-root/magento2-typesense) and [the German compound splitter](https://packagist.org/packages/run-as-root/german-compound-splitter) are available on Packagist.

```bash
composer require 'run-as-root/magento2-typesense:^1.3'
bin/magento module:enable RunAsRoot_TypeSense
bin/magento setup:upgrade
bin/magento hyva:config:generate
```

[Rebuild your Hyvä theme’s CSS](docs/storefront.md#hyvä-tailwind-css) so Tailwind includes the new templates. For production, include `bin/magento setup:di:compile` and `bin/magento setup:static-content:deploy` in your deployment.

### Connect a store view

Open **Stores → Configuration → TypeSense → TypeSense Search**. Start with **Default Config** and override settings for individual store views as needed.

1. In **General Settings**, set **Enable TypeSense Search** to **Yes**. Enter the host, port and **Admin API Key** for indexing. **Automatic** uses HTTPS except on localhost and loopback IPs. For a trusted HTTP-only service such as a private Docker container, select **HTTP** explicitly.
2. Choose a unique **Index Prefix** for the environment. Put a [search-only key](docs/configuration.md#search-only-key-scope) in **Search-Only API Key**. This value is public. Never put the admin key here.
3. If the browser cannot reach Magento’s internal Typesense host, set **Frontend Search Protocol**, **Frontend Search Host** and **Frontend Search Port** to the public endpoint. Use HTTPS on an HTTPS storefront and allow requests from its origin.
4. Save the configuration. Autocomplete and instant search are on by default. To use Typesense for category listings, enable **Instant Search Result Page → Replace Category Pages**.

### Build and verify the index

```bash
bin/magento cache:clean config
bin/magento typesense:health
bin/magento typesense:reindex
bin/magento typesense:collection:list
bin/magento typesense:product:check
bin/magento cache:clean full_page
```

With the default prefix and store code, look for the alias `rar_product_default` and a nonzero document count on a populated store. Search for a known SKU in the storefront and open the results page. If the CLI succeeds but the page is empty, check the browser’s `multi_search` request and the [key’s collection scope](docs/configuration.md#search-only-key-scope).

The health and list commands use the default connection. Reindexing and the [product check](docs/indexing.md#checking-and-repairing-products) use each enabled store view’s connection. Add `--store=default --sku=YOUR-SKU` to the check to compare one product with Magento. A skipped entity means no active store view has both the module and that entity enabled.

## Upgrading

Before upgrading to 1.0.1 or later, [check the indexing connection for each scope](docs/configuration.md#check-connections-before-upgrading). Remote hosts that used the old default switch to HTTPS. Explicit HTTP and HTTPS settings remain in effect.

From any version before 1.3.0, the [product index rebuild](#upgrading-from-12x) after `setup:upgrade` also applies.

### Upgrading from 1.3.x

Run `composer require 'run-as-root/magento2-typesense:^1.4'` from the Magento root, then `bin/magento setup:upgrade` and, in production mode, `bin/magento setup:di:compile`. `setup:upgrade` creates three new queues, so run it even when `setup:db:status` reports no change: without the queues, product updates are lost. No reindex is required. With **Use Message Queue** enabled, product work now has [its own queues and consumers](docs/indexing.md#queue-and-cron): run `typesenseProductFullReindexConsumer`, `typesenseProductPartialReindexConsumer` and `typesenseFollowUpReindexConsumer` next to `typesenseReindexConsumer`, and move your `multiple_processes` setting to the two product consumers. Without them, product updates stay in the queues. The scheduled full rebuild is published since 1.3.2 and has its own cron group, `typesense`: add it if you start cron groups one by one.

### Upgrading from 1.2.x

Run `composer require 'run-as-root/magento2-typesense:^1.3'` from the Magento root, then `bin/magento setup:upgrade`. The product index now depends on `cataloginventory_stock`, so `setup:upgrade` marks `typesense_product` as invalid and cron rebuilds all products once. Run `bin/magento indexer:reindex typesense_product` yourself to choose when. Run `cataloginventory_stock` in the same mode as `typesense_product`. Coming from 1.2.0, also deploy the updated static assets and flush the full page cache.

### Upgrading from 1.1.x

Run `composer require 'run-as-root/magento2-typesense:^1.3'` from the Magento root, then `bin/magento cache:clean config` and restart queue consumers. [**Refresh Variants on Review Changes**](docs/configuration.md#indexing) is off by default.

### Upgrading from 1.0.x

Run `composer require 'run-as-root/magento2-typesense:^1.3'` from the Magento root. [Rebuild the Hyvä theme](docs/storefront.md#hyvä-tailwind-css), deploy updated assets and restart queue consumers. Run `bin/magento typesense:reindex --entity=product` to refresh existing prices and stock, then `bin/magento cache:clean full_page`.

If you offer negotiated prices, review the [customer group settings](docs/storefront.md#customer-group-prices). Check the [queue format](docs/indexing.md#queue-and-cron) if you publish custom reindex messages.

### Upgrading from 0.x

Run `composer require 'run-as-root/magento2-typesense:^1.3'` from the Magento root. If you implement `AliasManagerInterface`, `CollectionManagerInterface` or `OverrideManagerInterface`, update your method signatures for the optional store ID before compiling.

1. Run `bin/magento setup:upgrade` to expire old virtual category filters. Rebuild the theme and deploy the updated static assets.
2. If you use conversational search, save the Typesense configuration again to provision the per-store models. The old shared model and history remain on the server.
3. Run `bin/magento typesense:reindex` and `bin/magento cache:flush`. Restart queue consumers.

[Rollback](docs/indexing.md#rollback) needs a successful 1.0 reindex that replaced an existing alias. See the [changelog](CHANGELOG.md) for the full release history.

## Documentation

| Task | Guide |
| --- | --- |
| Tune typo tolerance, field weights, stemming or hybrid search | [Configuration and defaults](docs/configuration.md) |
| Add filters, tile attributes or sort options | [Catalog attributes](docs/configuration.md#configurable-attributes) |
| Schedule updates, manage collections or recover an index | [CLI, queues and indexing](docs/indexing.md) |
| Suggest popular searches and moderate terms | [Search suggestions](docs/indexing.md#search-suggestions) |
| Pin or hide products, boost results or create virtual categories | [Merchandising](docs/merchandising.md) |
| Bring over synonyms, optimizers, positions and filters | [Migrating from ElasticSuite](docs/merchandising.md#migrating-from-elasticsuite) |
| Customize Hyvä templates, events or analytics | [Storefront reference](docs/storefront.md) |
| Add document fields, ranking signals or a custom indexer | [Extending the module](docs/extending.md) |

## Screenshots

<details>
<summary>View the Hyvä category page and Magento Admin</summary>

### Category listing

![Hyvä category listing with filters and product tiles](docs/images/frontend-category.png)

### Admin dashboard

![Typesense dashboard in Magento Admin](docs/images/admin-dashboard.png)

### Configuration

![Typesense connection and indexing settings](docs/images/admin-configuration.png)

### Collections

![Collection browser in Magento Admin](docs/images/admin-collections.png)

### Synonyms

![Synonym management in Magento Admin](docs/images/admin-synonyms.png)

</details>

## Contributing

Branch from `main` and keep each pull request focused on one change. The [development guide](CONTRIBUTING.md) covers local setup, PHP and JavaScript tests, and the disposable store used for browser tests. Coding agents can start with [AGENTS.md](AGENTS.md).

Released by [run_as_root](https://run-as-root.de/) under the [MIT license](LICENSE).
