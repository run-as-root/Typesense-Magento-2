# Merchandising

[Setup](../README.md#installation) · [Query Merchandiser](#query-merchandiser) · [Virtual categories](#virtual-categories) · [Boosting rules](#boosting-rules) · [ElasticSuite migration](#migrating-from-elasticsuite)

| Goal | Control | How it works |
| --- | --- | --- |
| Feature a particular product when someone searches for “daypack” | Query Merchandiser | Pin or hide product IDs with a Typesense override. |
| Show only blue daypacks in a category | Virtual category | Filter the category listing at query time. |
| Give in-season products a higher rank | Boosting rules | Adjust ranking within relevance buckets. |
| Set a category’s default order | Products in Category | Index Magento category positions and [sort the listing](storefront.md#category-page). |

## Query Merchandiser

Enable **Merchandising → Enable Query Merchandiser** in the [module configuration](configuration.md#merchandising). It is off by default.

1. Open **Stores → TypeSense → Query Merchandiser** and add a rule.
2. Enter the query, choose **Exact** or **Contains**, select the store view and activate the rule.
3. Search by product name or SKU. Pin products in the desired order or hide them from this query.
4. Save the rule. Search for the query in that store view to check the order.

Moving a rule to another view removes the old override. Deactivating or deleting a rule removes it from Typesense. Turning the feature off removes the active overrides for that scope and keeps the Magento rules for later use.

## Virtual categories

Enable **Replace Category Pages** and make sure any custom attributes in the rule have been [indexed](configuration.md#additional-attributes-to-index).

1. Open **Catalog → Categories** and select a saved category.
2. Select **Is Virtual Category**. Enter a **Virtual Category Root ID** to mirror another category, or build conditions on the product fields.
3. Choose **Save Virtual Rule** and check the category on the storefront.

A root can stand alone. Adding conditions narrows its matches. Virtual categories also include matches from their child categories. The module compiles the rule into `filter_by` when serving the listing, so changing a rule needs no product reindex. Saving a rule invalidates affected category pages and dependent filters.

Virtual categories and boosts share the condition builder. It supports nested ALL/ANY groups with TRUE or FALSE, resolves option IDs to the current store’s indexed labels and matches list entries exactly. Unsupported operators fail validation on save.

## Boosting rules

Open **Stores → TypeSense → Boosting Rules**. Choose a store view or **All Store Views**, select where the rule applies, and set a nonzero integer weight. Positive weights promote matching products and negative weights demote them. An optional date window includes both endpoints in the store’s time zone.

**Apply to Search Results** covers autocomplete and the results page. **Apply to Category Listings** needs Typesense category pages. A shopper’s explicit price or name sort takes precedence over relevance rules.

On text searches the sort uses `_text_match(buckets: N):desc` followed by `_eval([(<filter>):<weight>, …]):desc`. Rules reorder products inside the same relevance bucket. Lower **Boosting Rule Text Match Buckets** from its default of 10 to give rules more influence on short result lists. A category position sort uses positions before boosts.

The module skips and logs rules that are empty, cannot compile or contain parentheses in condition values that the Typesense `_eval` parser cannot handle. Saving or deleting a boost clears full-page cache. A date window taking effect later can require cached pages to expire.

## Migrating from ElasticSuite

The importer reads the `smile_*` tables directly. You can run it after removing the ElasticSuite code if the source tables remain. Missing tables cause that section to be skipped.

Start with a preview. Use `-v` to see individual skipped items and the reasons.

```bash
bin/magento typesense:import:elasticsuite --dry-run -v
```

Choose the sections to apply. Omitting all four section flags imports everything. The summary distinguishes new, updated, unchanged and skipped records.

```bash
# Import synonyms and boosts for one store view
bin/magento typesense:import:elasticsuite --synonyms --boosts --store=de

# Import global category settings, then refresh products and cached pages
bin/magento typesense:import:elasticsuite --positions --filters
bin/magento typesense:reindex --entity=product
bin/magento cache:clean full_page
```

### Synonyms

A synonym thesaurus becomes a multi-way synonym for each group of terms sharing a term ID. An expansion becomes a one-way synonym with the reference term as root. The importer skips inactive thesauri and single-term synonym groups.

Each group becomes one [shared synonym](indexing.md#shared-synonyms) for products and categories, identified by `es-thesaurus-<thesaurus_id>-<term_id>`. Store 0 becomes all store views, other assignments become single store views. With `--store`, only that store view is added.

Repeating the import updates the words and adds missing store views and content types. It overwrites words edited in the Admin, creates deleted synonyms again and never removes a store view or content type. Synonyms that versions before 1.6.0 imported per collection are replaced by the shared one. If a saved synonym could not be pushed to a collection, run the import again. A rebuild with **Zero-Downtime Reindexing** applies it too.

### Optimizers

The importer converts `constant_score` values to rounded weights. ElasticSuite multiplies a score by `1 + value / 100`. Typesense ranks products by weight within a bucket, so check the resulting order. The prefix `ES optimizer #<optimizer_id>:` identifies an existing rule on later runs. Changing that prefix can cause a second import.

- Store, date range and search containers determine the scope. Quick search and product autocomplete map to search results. The category container maps to category listings.
- Optimizers limited to particular queries or categories are created **inactive**. Activating them broadens their scope. Review the reported limitations first. Subsequent imports preserve the rule’s active state.
- The importer preserves supported comparisons and list operators. For SKU “contains” and “does not contain”, it expands whole-word matches into a list of the currently matching SKUs. The summary reports the expansions.
- The importer skips inactive optimizers, unsupported scoring models, zero weights, fields outside the filterable set, unsupported operators and values with parentheses. Conversion also skips option attributes and FALSE groups, even though the native editor supports them.

### Category positions

ElasticSuite stores positions in `smile_virtualcategory_catalog_category_product_position`. The importer writes global positions to `catalog_category_product.position` so merchants can edit them under **Products in Category**.

- A product inherited by an anchor category needs an explicit assignment to receive a position.
- Products with no position or a zero position follow the highest imported position, preserving their Magento order.
- Store-specific positions and products outside the category listing are reported and skipped.
- Blacklisted products become per-store hide rows in `run_as_root_typesense_category_merchandising`. The module synchronizes these rows to Typesense and has no separate editor for them.

With `--store`, the positions section only imports hidden products for that view. Omit `--store` for global positions and reindex products afterward.

### Category filters

The importer reads `smile_elasticsuitecatalog_category_filterable_attribute` and writes [TypeSense Filters](storefront.md#filters-per-category). “Always hidden” (1) stays hidden and “Always displayed” (2) becomes “Always shown”. Auto (0) needs no row.

The imported rows replace each affected category’s settings. A category with no importable rows keeps its previous settings. Filter position, facet size, sort order and minimum coverage are outside the import. These settings are global, so omit `--store` and clean full-page cache afterward.
