# Indexing and CLI

[Setup](../README.md#installation) · [Configuration](configuration.md#indexing) · [Rollback](#rollback) · [Queue and cron](#queue-and-cron) · [Synonyms](#synonyms) · [Search suggestions](#search-suggestions)

Run commands from the Magento root. The module indexes an entity for a store view only when the view is active and both the module and the entity are enabled there. The Admin store is excluded.

## CLI commands

| Command | Purpose |
| --- | --- |
| `bin/magento typesense:health` | Check connectivity to the default Typesense server. |
| `bin/magento typesense:collection:list` | List document counts and aliases on the default connection. |
| `bin/magento typesense:product:check [--store=CODE] [--sku=SKU] [--id=ID] [--repair]` | [Inspect live product indexes](#checking-and-repairing-products) and optionally fix differences. |
| `bin/magento typesense:reindex [--entity=TYPE]` | Reindex one entity or all enabled entities directly. A disabled type is reported as skipped. |
| `bin/magento typesense:collection:rollback --entity=TYPE --store=CODE` | Restore the previous live collection for one store view. |
| `bin/magento typesense:suggestions:seed [--limit=N] [--store=CODE]` | Seed suggestions from Magento search history. |
| `bin/magento typesense:suggestions:import --source=PATTERN [--store=CODE]` | Copy terms and counts from a Typesense collection. |
| `bin/magento typesense:synonyms:import --source=PATTERN [--entity=product\|category] [--store=CODE] [--dry-run]` | Import stored synonyms into Magento. |
| `bin/magento typesense:synonyms:merge [--dry-run]` | [Merge equal synonyms of single collections](#synonyms-of-a-single-collection) into shared ones. |
| `bin/magento typesense:import:elasticsuite [--synonyms] [--boosts] [--positions] [--filters] [--dry-run] [--store=CODE]` | [Migrate from ElasticSuite](merchandising.md#migrating-from-elasticsuite). |
| `bin/magento typesense:collection:delete NAME --force` | Permanently delete the named collection. Check the alias and rollback target first. |
| `bin/magento typesense:collection:delete --entity=TYPE --force` | Purge each store view’s aliases and collections on its configured server. Disable indexing for that entity everywhere first. Also accepts the retired types `customer`, `order`, `store` and `system_config`. |

## Checking and repairing products

The Admin dashboard and `bin/magento typesense:product:check` show each store’s endpoint, alias, live collection, document count and most recent successful full import in UTC. A dash means no import was recorded for the current target, for example after rollback. For database queues, the pending count and oldest update cover the two product queues and all stores. Check `typesense.reindex.product.full` and `typesense.reindex.product.partial` on the broker for external queues.

```bash
bin/magento typesense:product:check --store=de --sku=BAG-1 --sku=BAG-2
bin/magento typesense:product:check --store=de --sku=BAG-1 --repair
bin/magento typesense:product:check --store=de --id=123 --repair
```

By default the command only reads data. Repeat `--sku` and `--id` for up to 100 products. Use an ID for a deleted product. The check compares SKU, name, visibility, stock status, prices, category IDs, rating and review count. It reports missing or obsolete documents and lists changed fields. Allow pending indexers and queue consumers to catch up before repairing.

`--repair` requires one store code and explicit products. It reindexes differences and their parents directly under the store’s product lock, then checks the requested IDs again. During a full rebuild of the store the repair is left to that rebuild, so the second check can still report the differences. A missing collection needs a full rebuild. The command exits unsuccessfully for outstanding differences, missing or unavailable indexes, invalid input or an explicitly selected disabled view. A check across all stores skips disabled views.

## Store views and collections

The storefront uses `<prefix>_<entity>_<store code>`. With the prefix `rar` and the store code `de`, a typical installation looks like this.

| Entity | Magento indexer ID | Storefront name | Example collection with versioning enabled |
| --- | --- | --- | --- |
| `product` | `typesense_product` | `rar_product_de` | `rar_product_de_v2` |
| `category` | `typesense_category` | `rar_category_de` | `rar_category_de_v2` |
| `cms_page` | `typesense_cms_page` | `rar_cms_page_de` | `rar_cms_page_de_v2` |
| `suggestion` | `typesense_suggestion` | `rar_suggestion_de` | `rar_suggestion_de` (unversioned) |

Categories belong to the store’s root tree. CMS pages belong to that view or all stores. Products carry prices in the store view’s default display currency. The storefront converts them using Magento exchange rates for display, price filters, grouped products, recommendations, analytics and structured data. Reindex products after changing the default display currency.

## Full rebuilds

With **Zero-Downtime Reindexing** enabled, the storefront continues to read the live alias while Magento builds its replacement.

1. Magento creates a versioned collection and imports the entity’s documents in batches. A rejected row fails the import. Typesense answers an import only after it has indexed the whole batch, embeddings included, and while it does, its other requests (deleting documents, listing collections, writing a synonym, switching an alias) can take as long. So every request of the three steps, and of a partial update, has the [**Indexing Request Timeout**](configuration.md#indexing) to complete (120 seconds by default), whatever PHP’s `default_socket_timeout` is. A request that isn’t complete by then is sent once more; after that the rebuild of the store view fails and is not repeated. If batches need longer, lower **Batch Size** or raise the timeout. A proxy in front of Typesense needs a read timeout above it.
2. Magento reapplies synonyms and merchandising overrides. If this fails while replacing a live collection, the old collection stays live. On a first build with no live collection, Magento logs these errors and makes the imported catalog available.
3. Magento switches the alias, records its previous target for rollback and cleans up older versions. A schema change clears the cached field list and full pages, including when a dynamic category sort field disappears. Cleanup errors do not prevent cache invalidation.

The first switch from an unversioned collection has to remove the collection occupying the alias name. Plan that migration separately. With versioning off, Magento reuses the existing schema, writes batches in place and removes stale documents only after all imports succeed. A failed in-place build can leave earlier batches visible.

Full and partial reindexes share a lock per store view and entity. A partial update doesn't wait for the build and swap of a full rebuild: it [notes its entities](#queue-and-cron) for that store view, and the rebuild writes them after the swap. A partial update waits for another partial update, and a full rebuild waits for both. After five minutes a lock timeout fails the job so the caller can retry.

### Search checks before a swap

In **Search → Pre-swap Search Checks**, choose the store view and enter a JSON list of up to 25 checks. Use catalog queries and SKUs suitable for logging.

```json
[
  {"query": "travel bag", "top": 5, "include": ["BAG-1"], "exclude": ["BAG-2"]},
  {"query": "backpack"}
]
```

Every query must return a product. `top` defaults to 5 and accepts 1–50. The top results must contain every SKU in `include` and none in `exclude`. Leave the setting empty to disable checks.

During a versioned product rebuild, Magento runs the queries on the live and candidate collections after applying synonyms and merchandising. It uses the store’s search settings with analytics disabled. The `Typesense ranking comparison` log entry shows both ordered SKU lists and any failed expectations. A change in order alone is informational.

Start in report-only mode. Enable **Block Replacement on Failed Search Checks** to keep the current alias live on a failed check or query error. The first build still goes live. In-place builds and partial updates skip these checks.

### Rollback

To switch the German store’s product alias back to its previous collection, run the following command.

```bash
bin/magento typesense:collection:rollback --entity=product --store=de
```

Magento verifies that the current alias matches its recorded swap and the previous target still exists. Rollback refuses to run during indexing, with missing history or against an unverified version. After an upgrade from 0.x, first complete a versioned rebuild that replaces an existing alias. A rollback clears schema-dependent caches. It does not undo Magento catalog edits.

## Magento indexers

**Update on Save** handles product, category and CMS page changes. Category changes can also update affected products and invalidate dependent virtual category filters. **Update by Schedule** uses Magento’s change logs and requires cron.

The product index depends on `catalog_product_price`. Invalidating that index, for example after applying price rules, also invalidates `typesense_product`. The Magento cron job `indexer_reindex_all_invalid` then rebuilds products. The product materialized view also subscribes to media gallery and tier price changes.

The product index also depends on `cataloginventory_stock`. Stock status and quantity increments come from Magento’s stock registry, so the module runs with and without MSI. With MSI, its plugins answer from the stock of each store’s website. Without MSI, the default stock applies to every website. Stock item saves reach the index through the product materialized view. With Update by Schedule, Magento updates the stock index first. With Update on Save, a stock reindex also refreshes the affected products. Without MSI, placing an order reindexes stock and prices, so the ordered products can be refreshed twice.

Without MSI, run `cataloginventory_stock` in the same mode as `typesense_product`. With **Update on Save** for products and **Update by Schedule** for stock, the default for new installations, a stock item save does not refresh the product. `in_stock` then stays stale until the next product save or full rebuild. `typesense:reindex` warns when the two modes differ.

Product saves, bulk attribute edits and deletions follow the **Typesense product** indexer mode, even when **Product Price** runs on a different schedule. With Update on Save, changes are dispatched after the write. With Update by Schedule, allow the product change log to run.

When MSI processes a reservation or cancellation that changes salability, the module refreshes the affected products and their parents. Keep Magento’s `inventory.reservations.updateSalabilityStatus` consumer running. Source item saves, for example through `POST /V1/inventory/source-items` or an ERP import, also refresh the saved products and their parents. MSI copies only the default source to the legacy stock item, so without this a change on any other source would wait for the next full rebuild. Shops without MSI have no reservations and need no consumer for stock. The update resolves stock for each store’s website and honors **Exclude Out-of-Stock Products**. Review aggregation also triggers a refresh. Both paths use the configured Typesense queue setting. Review aggregation refreshes only the reviewed product. If you index variants and show their parent’s rating through a custom review resolver, enable **Refresh Variants on Review Changes** in **Indexing**. A review change then also refreshes the variants of the reviewed product. The setting applies to all stores and is off by default. Check the live document before diagnosing a stale browser or proxy response.

Each product batch loads category assignments, tier prices and review summaries together for the current IDs. The next batch replaces the review data, including products without reviews.

### Queue and cron

With **Use Message Queue** enabled, the Admin, the Magento indexers and the scheduled full rebuild publish their work. Product work has its own queues, so a full product rebuild and the partial product updates don't wait for each other in line:

| Queue | Consumer | Work |
|---|---|---|
| `typesense.reindex.product.full` | `typesenseProductFullReindexConsumer` | Full product rebuilds |
| `typesense.reindex.product.partial` | `typesenseProductPartialReindexConsumer` | Partial product updates |
| `typesense.reindex` | `typesenseReindexConsumer` | Every other entity type, full and partial |

A full rebuild publishes one message per indexable store view, so multiple workers can process different views in parallel. A message without an entity type, which only a custom publisher sends, rebuilds every entity type from `typesense.reindex`, products included.

A partial update is one message for all store views. It doesn't wait for the build and swap of a full rebuild: it notes its entities for that store view in the table `run_as_root_typesense_pending_update` and goes on with the next store view. This also holds for direct updates and for every entity type.

After the swap the rebuild writes the noted entities in batches of 500, before another update can write the store view. It does so after a failed build too, into the collection that stayed live. Updates are still noted while it writes. Then it stops noting and writes what arrived meanwhile; during this last step an update of that store view waits as it does for another update. A batch gets one attempt: if it cannot be written, it is logged as an error with its entity IDs and dropped, and the rebuild goes on with the next batch.

If the rebuild’s process is stopped before it wrote the noted entities, they are written later: each update of that store view and entity type writes one batch of them, and the next rebuild writes the rest. A rebuild that could not set its mark logs a warning, and updates wait for it as they did before 1.4.0.

- `bin/magento indexer:reindex typesense_product` follows the Magento queue setting.
- `bin/magento typesense:reindex --entity=product` runs directly, even with the queue enabled.
- `typesense_reindex` starts a full rebuild when **Enable Cron Reindexing** is on, and follows the Magento queue setting: with the queue enabled it publishes the rebuild, otherwise it runs it directly. The default schedule is daily at 02:00. The job has its own cron group, `typesense`, so a direct rebuild doesn't hold back the jobs of the `default` group. If you start cron groups one by one (`bin/magento cron:run --group=…`), add this group.

Run all three consumers with Magento’s cron consumers runner or a process supervisor. If `cron_consumers_runner` lists its consumers in `app/etc/env.php`, add all three. To start one worker manually, use `bin/magento queue:consumers:start typesenseProductPartialReindexConsumer`. For parallel workers, configure `multiple_processes` under `cron_consumers_runner`:

```php
'cron_consumers_runner' => [
    'multiple_processes' => [
        'typesenseProductFullReindexConsumer' => 3,
        'typesenseProductPartialReindexConsumer' => 2,
    ],
],
```

Several `typesenseProductFullReindexConsumer` processes rebuild several store views at the same time. The queues use Magento’s default connection, including AMQP, STOMP or the database according to the store configuration. `bin/magento setup:upgrade` creates the queues and the table. Run it after every upgrade of the module, also when `setup:db:status` reports no change: a message published to a queue that doesn't exist is lost.

The consumers share one handler. It discards malformed messages and logs the error without the payload. Custom publishers should use `ReindexPublisher`. Only an explicit null `entity_type` with no store or IDs requests all entities. A partial failure gets up to five attempts in total. Full rebuilds are never automatically retried.

## Synonyms

Manage synonyms in **Stores → TypeSense → Synonyms**. A synonym with a root is one-way: a search for the root also finds the other words, but not vice versa. The rest are multi-way.

### Shared synonyms

A shared synonym is entered once and applies to every collection in its scope:

- **Applies to** takes all store views, whole websites, single store views or a mix. All store views and whole websites include store views that are added later.
- **Search in** selects the entity types, by default products and categories. It lists every registered entity indexer whose collection the module rebuilds, custom ones included.

Saving writes the synonym to the live collections of all indexed store views in scope and removes it from those that left the scope. If a collection can’t be updated, the Admin names it. Save the synonym again once Typesense responds. A rebuild with **Zero-Downtime Reindexing** applies the synonyms in scope to each new collection, so a new store view gets them with its first full reindex. Without that setting, a rebuild leaves the synonyms of a collection as they are.

Code can use [`SharedSynonymRepositoryInterface`](../Api/SharedSynonymRepositoryInterface.php) to store shared synonyms. The next full rebuild with **Zero-Downtime Reindexing** writes them to Typesense.

### Synonyms of a single collection

A synonym can also belong to one collection. These are below the shared synonyms, under **Synonyms of a single collection**. Magento stores them against the alias, so they survive a rebuild, but not a change of the index prefix or the store code. Where a collection has its own synonym with the same Typesense ID as a shared one, its own applies until you delete it. Saving the shared one names these collections.

To turn equal synonyms of several collections into one shared synonym, preview the result and then merge them:

```bash
bin/magento typesense:synonyms:merge --dry-run
bin/magento typesense:synonyms:merge
```

A merged synonym covers the same collections as before. If it was in every indexed store view of a website or of the installation, its scope is that website or all store views. Synonyms of aliases that no indexed store view uses stay as they are, and so do those whose Typesense ID belongs to a shared synonym with other words or another scope. If the shared synonym with that ID has the same words and covers the collection, the collection’s own one is removed. A collection that couldn’t be updated produces a nonzero exit code. Save the shared synonym in the Admin to try again.

### Import from another collection

To bring in another Typesense collection’s synonyms, start with a dry run.

```bash
bin/magento typesense:synonyms:import --source='shop_{store}-products' --entity=product --store=de --dry-run
```

`{store}` expands to the store code. Omit `--store` to process every enabled view. The default entity is `product` and the other supported target is `category`. The import reads and pushes synonyms using the default connection. Check that the source and destination aliases are there before removing `--dry-run`.

The imported synonyms belong to the single collections. Merge them afterwards to share equal ones. Repeating the import skips unchanged words and roots, but creates merged synonyms again. Missing sources produce a warning. A failed store or synonym, or no matching source in any store, produces a nonzero exit code.

## Search suggestions

The header suggests popular queries from a store-specific collection. The module uses the [Typesense 29 search analytics API](https://typesense.org/docs/29.0/api/analytics-query-suggestions.html). [Typesense 30](https://typesense.org/docs/30.0/api/analytics-query-suggestions.html) changed the rule format. The module’s `analyticsV1` integration targets the 29.x format.

For self-hosted Typesense 29, enable analytics with `--enable-search-analytics=true` and `--analytics-dir=<writable-directory>`, or the corresponding `TYPESENSE_ENABLE_SEARCH_ANALYTICS` and `TYPESENSE_ANALYTICS_DIR` environment variables. Without analytics, the server can accept a rule without counting searches. The default self-hosted flush interval is 3,600 seconds. The minimum is 60 seconds.

### Provisioning and imports

```bash
bin/magento typesense:reindex --entity=suggestion
bin/magento typesense:suggestions:seed --store=de --limit=500
```

A full suggestion reindex uses the store view’s connection. It creates the collection with `q`, `count` and optional `is_valid` fields, sets up a `popular_queries` rule from the product alias, seeds a new collection and runs the suggestion check. A compatible collection keeps its counts. Legacy search-term exports, including versioned exports, are replaced.

The rule name ends in `_popular`. It uses `expand_query: true` and the configured **Suggestion Limit**. A product alias swap leaves the rule intact. The module updates the rule only if it changes, since an update discards counts awaiting a flush. Partial suggestion updates do nothing.

- **Seed from Magento.** The seed reads the most popular active rows with results from `search_query`. The limit defaults to **Suggestion Limit** and cannot exceed it. Historical popularity can outweigh new searches until their counts catch up.
- **Import from Typesense.** Use `bin/magento typesense:suggestions:import --source='shop_{store}-suggestions' --store=de`. The command reads `q` and `count` from that store view’s server, takes the most frequent terms up to the limit, imports and prunes them. It warns on missing sources and fails if none match or an import fails.

Both paths normalize and filter terms and use the same document ID as Typesense analytics (wyhash v5 of the normalized query). They create missing terms and preserve existing counts.

### What gets counted

The header’s product search and the initial results query count toward popularity. The module suppresses analytics for wildcard listings, filters, sorting, pagination, facet queries, direct-match checks, recommendations, cross-sells, suggestions, Admin searches and AI answers.

Typesense groups successive keystrokes by visitor and can expand the final prefix to the top result’s matching token. The storefront supplies a random `x-typesense-user-id` in the multi-search URL to distinguish visitors behind a proxy. It uses `typesense-visitor-id` in local storage when available and a page-local ID otherwise.

Only searches with results enter the popular-query rule. Cache hits can reduce counts because Typesense does not count identical cached requests again during their TTL. To count more requests, disable **Enable Server-Side Search Cache** and monitor the extra search load.

### Abuse protection

Suggestions display text entered by other visitors. A client can choose its own visitor ID, so the module checks terms before displaying them.

- `SuggestionPruner` checks the top terms against the product index in batches of 50. It uses search visibility, the store’s search settings and `enable_analytics: false`. Only matching terms get `is_valid: true`.
- The check runs after provisioning, seeding or importing and on the `typesense_suggestion_prune` schedule. A new search can take both an analytics flush and a prune cycle to appear.
- Pruning deletes blocked substrings, overlong terms, terms containing `@`, `://` or `www.` and terms made up mostly of nonletters. A repeated query can reappear with a fresh count and must pass validation again.
- The header requests valid terms with at least **Suggestion Minimum Count** hits and repeats the content checks in the browser. The blocked list is visible in the page.

Popular terms can still skew rankings. Consider rate limits at the proxy, a higher minimum count or setting **Popular Searches Count** to zero.
