# Contributing to Typesense for Magento 2

Branch from `main`. Keep a pull request focused on one change. For a bug, include the reproduction, a regression test and the result after the fix. For a visible change, include desktop and mobile screenshots made with synthetic data. Report which checks ran, which were skipped and which Magento, PHP and Typesense versions you used.

## Local development

Use a disposable Magento installation with a compatible PHP version and its own Typesense server. The PHP tests load Magento classes, including classes outside the module’s direct Composer dependencies. Run them with the Magento autoloader.

From the Magento project root, clone your fork or the upstream repository into `extensions/Typesense-Magento-2` and add it as a Composer path repository.

```bash
git clone https://github.com/run-as-root/Typesense-Magento-2.git extensions/Typesense-Magento-2
composer config repositories.typesense '{"type":"path","url":"extensions/Typesense-Magento-2","options":{"symlink":true}}'
composer require 'run-as-root/magento2-typesense:@dev'
bin/magento module:enable RunAsRoot_TypeSense
bin/magento setup:upgrade
```

Edit the checkout in `extensions/`. Follow [the installation guide](README.md#installation) for the theme build, connections and first index. Use the project’s PHP environment. For example, in Warden prefix PHP commands with `warden env exec -T php-fpm` from the Magento root.

## PHP checks

From the Magento root, run PHPUnit and PHPStan 2 against the installed module. Set `PHPSTAN_PHAR` to the path to a PHPStan 2 PHAR available in your PHP environment. [CI](.github/workflows/ci.yml) uses a separate PHAR because Magento can ship an older major version.

```bash
module=extensions/Typesense-Magento-2
vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php --do-not-cache-result "$module/Test/Unit"
php "$PHPSTAN_PHAR" analyse -c "$module/phpstan.neon" --autoload-file vendor/autoload.php --no-progress
```

The module uses PHPStan level 6 and the [Magento coding standard](.phpcs.xml). From the module checkout, run `composer validate --no-check-lock` when changing package metadata.

### Integration tests

These tests write and remove real collections, aliases and Magento flags. Use an isolated installation with a dedicated Typesense instance. Enable product indexing in **exactly one** active store view with at least three indexable products. Set the following variable only for this test command, from the Magento root.

```bash
TYPESENSE_TEST_MAGENTO_ROOT="$PWD" vendor/bin/phpunit --no-configuration \
  --bootstrap vendor/autoload.php --do-not-cache-result \
  vendor/run-as-root/magento2-typesense/Test/Integration
```

Without `TYPESENSE_TEST_MAGENTO_ROOT` the suite skips these tests. Check the assertion and skip counts. The fixture verifies a temporary prefix before writing documents. After an interrupted run, check for leftover collections starting with `integration_` on the test server.

### Reproduce the Mage-OS job

From the module checkout on a machine with Bash, Docker and OpenSSL, run `bash Test/ci/mage-os.sh`. The job installs this checkout in Mage-OS 4.1.0 on PHP 8.4 with MariaDB 11.8, OpenSearch 3 and Typesense 29. It compiles DI, seeds three synthetic products and verifies suggestion analytics and public pricing. PHPUnit 12 runs the unit and integration suites and fails on notices, skipped tests or an empty suite.

Run `TYPESENSE_CI_WITHOUT_MSI=1 bash Test/ci/mage-os.sh` to repeat the job without Magento Inventory, as CI does in a second job. The script replaces every inventory package in the disposable project, as merchants without MSI do, and excludes the tests in the `msi` group.

The [catalog tests](Test/ci/CatalogUpdatesTest.php) run last, only in this disposable store. They check stock flags and queued removal and restoration when a shopper reserves the last units and cancels, and when a source item goes out of stock and back (MSI only). Stock item saves must update the stock flag with Update on Save and Update by Schedule. They also check for duplicate jobs and exercise saves, bulk status changes and deletions in all four combinations of product and price indexer modes. The tests read the live Typesense documents directly and verify that the alias still points to the same collection.

The services run on a temporary Docker network without published ports. The script removes the containers, volumes and network on exit. No Magento credentials are required. Set `MAGE_OS_COMPOSER_CACHE` to an absolute, writable directory to reuse downloads between runs.

Mage-OS 4.1.0 requires Predis 2. The disposable project excludes advisories `PKSA-f9j7-4qg7-xnh7` and `PKSA-b567-hr8h-6y87` from Composer’s dependency blocking for this job only. The test store runs without Redis. Keep these exceptions out of merchant projects and remove them when the dependency constraint allows a patched version.

## JavaScript and browser checks

Run Node commands from the **module checkout**. CI uses Node 22.

```bash
npm ci
npm test
```

Playwright changes Admin data, including synonyms, category rules and query overrides. Use a disposable store with an English Admin and a test account that can sign in through the standard login form. Supply credentials through the environment and keep saved sessions and reports out of Git.

| Variable | Value |
| --- | --- |
| `PLAYWRIGHT_BASE_URL` | Storefront URL |
| `MAGENTO_ADMIN_FRONTNAME` | Admin path segment, e.g. `backend` |
| `MAGENTO_ADMIN_USER`, `MAGENTO_ADMIN_PASSWORD` | Test account credentials |
| `TYPESENSE_SEARCH_URL` | Typesense URL reachable from the test runner |
| `TYPESENSE_SEARCH_API_KEY` | Search-only key for the test catalog |
| `TYPESENSE_PRODUCT_COLLECTION` | Store view’s product alias, default `rar_product_default` |

Enable the Query Merchandiser and index at least two products with distinct SKUs. The category tests edit category ID 6. The storefront tests expect a Hyvä theme, working autocomplete, instant search, replaced category listings and sample data like Magento’s Gear catalog. Include `/gear/bags.html`, `/gear/watches.html` (category 6) and `/joust-duffle-bag.html`. For full coverage, make “bag” return multiple pages with a directly addable product and leave conversational search and recommendations off.

```bash
npx playwright install chromium
npm run test:e2e:admin
npm run test:e2e:frontend
npm run test:e2e -- --ui
```

The CI bootstrap provisions Typesense in GitHub Actions only. CI skips the Hyvä storefront without `HYVA_AVAILABLE`. Run the relevant flows locally and check the browser console, failed requests, rendered results and screenshots before submitting a storefront change.
