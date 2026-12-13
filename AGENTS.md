# Working on this module

This checkout contains the Magento module `RunAsRoot_TypeSense`, published as `run-as-root/magento2-typesense`. Use **Typesense** in prose and preserve `TypeSense` in PHP namespaces, Magento identifiers and existing Admin labels.

## Start here

- Read [the setup guide](README.md) and [the contributor guide](CONTRIBUTING.md). The latter gives the working directory, prerequisites and commands for each test suite.
- Check [composer.json](composer.json) for PHP and dependency constraints and [the workflow](.github/workflows/ci.yml) for the Magento matrix. The module targets PHP 8.3+ and uses strict types.
- Work in the module checkout. Keep Magento core, `vendor/` and generated files untouched. Use Magento extension points and prefer the [existing events and DI arguments](docs/extending.md). Avoid unrelated formatting changes.

## Find the relevant code

| Area | Start with |
| --- | --- |
| Configuration | `etc/adminhtml/system.xml` for labels and scope, `etc/config.xml` for defaults, `Model/Config/TypeSenseConfig.php` and its interface for reads |
| Indexing | `etc/indexer.xml`, `etc/mview.xml`, `etc/events.xml`, `Model/Indexer/`, `Observer/CatalogChange.php` |
| Collections and imports | `Model/Collection/`, `Model/Indexer/BatchImportService.php`, `Model/Client/`, `Console/Command/` |
| Background work | `Model/Indexer/ReindexDispatcher.php`, `Queue/`, `Cron/` and the related `etc/` XML |
| Merchandising | `Model/VirtualRule/`, `Model/Boost/`, `Model/Merchandising/`, `Model/Curation/` |
| Admin | `Controller/Adminhtml/`, `Block/Adminhtml/`, `Ui/` and `view/adminhtml/` |
| Storefront | `Observer/LayoutLoadBefore.php`, `ViewModel/Frontend/`, `view/frontend/layout/`, `view/frontend/templates/` and `view/frontend/web/js/listing-core.js` |

## Preserve behavior

- Keep changes compatible with existing `Api/` contracts, DI preferences and plugins. Magento intercepts public methods, so avoid making interceptable classes or methods final. Use explicit nullable parameter types.
- Pass the store ID through configuration, schema, connection and collection lookups. Cover two store views when changing scope. A store can override the default endpoint, prefix, root category and attribute labels.
- Preserve the [reindex and rollback guarantees](docs/indexing.md#full-rebuilds). Stream documents in batches, keep document IDs stable strings and check each import result. Full, partial and queued updates must agree on locks, alias targets and cache invalidation.
- Keep secrets out of markup, logs, fixtures and screenshots. Only the search-only key belongs in storefront configuration. Treat all indexed storefront fields as public.
- Keep Hyvä components CSP-compatible. Use registered Alpine components and Hyvä’s CSP registration for inline scripts. Keep document text out of raw HTML and avoid RequireJS, jQuery and Knockout on the storefront. Follow the [template and event contracts](docs/storefront.md).
- Update the matching guide when changing an option, command, event, public method or required deployment step. Keep `CLAUDE.md` as a pointer to this file.

## Verify the change

Add a regression test close to the affected code. Use [the documented commands](CONTRIBUTING.md#php-checks) and match checks to the change.

- PHP and XML changes call for `Test/Unit` and PHPStan. Check DI compilation for plugins, constructor changes and XML wiring. Run `setup:upgrade` for schema and data patches on a disposable installation.
- Indexing and collection changes need `Test/Integration` against a dedicated test server. Confirm the tests ran. They skip without a configured Magento root.
- For storefront logic, run `npm test` from this checkout. Rebuild [Hyvä CSS](docs/storefront.md#hyvä-tailwind-css) when template classes change. Verify the affected Admin or storefront flows with `Test/e2e`, including the browser console and network requests.
- For documentation, check relative links, heading anchors and command examples. Edit `docs/images/typesense-hero.svg` as the source for the README illustration. Refresh the PNG fallback from the 1280 × 420 SVG with reduced motion and a 1.5× device scale. Preview both at narrow and wide widths.
- Keep credentials, generated files, test output and `composer.lock` out of commits. State any checks you could not run.
