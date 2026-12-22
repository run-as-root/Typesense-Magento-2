# Configuration

[Setup](../README.md#installation) · [Indexing](indexing.md) · [Merchandising](merchandising.md) · [Storefront](storefront.md)

Open **Stores → Configuration → TypeSense → TypeSense Search**. Use the scope switcher to change one store view. The tables use the English Admin labels from [system.xml](../etc/adminhtml/system.xml) and the [module defaults](../etc/config.xml). A dash means the setting starts empty.

Use **Default Config** for logging, batch size, the indexing request timeout, the suggestion check schedule, zero-downtime reindexing, cron settings, the message queue and conversation TTL. These settings apply to all stores.

- [Connection and keys](#general-settings)
- [Indexing](#indexing) and [recommended sort](#recommended-sort)
- [Search relevance](#search), [results](#instant-search-result-page) and [autocomplete](#autocomplete)
- [Merchandising](#merchandising) and [tracking](#tracking)
- [Semantic and hybrid search](#semantic-and-hybrid-search), [AI answers](#conversational-search) and [product recommendations](#product-recommendations)
- [Attributes, tiles and sort options](#configurable-attributes)

## General Settings

| Setting | Default | Effect |
| --- | --- | --- |
| Enable TypeSense Search | No | Enables the module for this scope. Disabled store views are skipped during indexing. |
| Protocol | Automatic (`auto`) | HTTPS for remote hosts, HTTP for `localhost`, IPv4 loopback (`127.0.0.0/8`) and IPv6 loopback (`::1`). Select HTTP explicitly for a trusted private HTTP service. |
| Host | `localhost` | Hostname reachable from PHP, e.g. `typesense` on a container network. |
| Port | 8108 | Port of the server-side endpoint. |
| Admin API Key | — | Server-side key for indexing and managing collections, synonyms, overrides and analytics rules. Magento stores it encrypted. |
| Search-Only API Key | — | Public browser key for the store’s searchable collections. |
| Index Prefix | `rar` | Namespace for collection names. Use a distinct prefix per environment. Changing it requires new key permissions and a full reindex. |
| Hide Search Prices for Customer Groups | None | Select groups that receive negotiated prices. The [storefront](storefront.md#customer-group-prices) hides public prices and price controls for them. |
| Enable Logging | No | Exposes a configuration flag. In 1.0, indexing warnings and failures go to Magento’s logger independently of this setting. |
| Frontend Search Protocol | Automatic | Uses the resolved indexing protocol. Select HTTPS for an HTTPS storefront if indexing uses HTTP. |
| Frontend Search Host | — | Browser hostname. Falls back to Host. |
| Frontend Search Port | — | Browser port. Falls back to Port. |

For a public endpoint like `https://search.example.com`, enter `https`, `search.example.com` and `443` separately. Confirm the storefront origin can reach the endpoint and that its CORS and content security policies allow the request.

### Check connections before upgrading

In 1.0.1, **Automatic** replaces the old HTTP default. It uses the indexing host for the current store view and keeps the configured port. A Docker service name such as `typesense` counts as remote.

In **General Settings**, check **Host**, **Protocol** and **Port** at **Default Config**, then at each website and store view. A store can override the host while inheriting HTTP from its website. Check any locked settings in your deployment configuration too.

To see which values are saved, substitute your website and store codes for `base` and `default` and run these commands from the Magento root.

```bash
for field in host protocol port; do
    path="run_as_root_typesense/general/$field"
    echo "$field (default, website, store view)"
    bin/magento config:show "$path"
    bin/magento config:show --scope=websites --scope-code=base "$path"
    bin/magento config:show --scope=stores --scope-code=default "$path"
done
```

For each field, use the store view value first. If it is blank, check the website and then the default scope. If all three protocol values are blank, the old default was HTTP.

- **Remote service** — Check that the port accepts HTTPS and Magento trusts the certificate. Change any saved or inherited HTTP to HTTPS at the appropriate scope.
- **Trusted HTTP-only service** — Save HTTP explicitly at the narrowest applicable scope before upgrading. For example, run `bin/magento config:set --scope=stores --scope-code=default run_as_root_typesense/general/protocol http` for the `default` store view.
- **Loopback** — The automatic setting keeps HTTP. An explicit HTTPS setting still takes precedence.

After deployment, run `bin/magento cache:clean config` and restart queue consumers. Run `bin/magento typesense:health` to see the resolved protocol and test the default store view. Check overrides for other store views separately.

### Search-only key scope

The search-only key is visible in the page source. Grant only `documents:search` on the public collections this storefront needs. Never give it access to private indexes or conversation history. Check that every field you index is suitable for public search, even if your theme hides it.

For a store with prefix `rar` and code `default`, use this request body with the [Typesense key creation API](https://typesense.org/docs/29.0/api/api-keys.html) from a trusted server.

```json
{
  "description": "Default storefront",
  "actions": ["documents:search"],
  "collections": [
    "rar_product_default",
    "rar_category_default",
    "rar_cms_page_default",
    "rar_suggestion_default"
  ]
}
```

Replace the prefix and store code with yours. The storefront searches the stable [aliases](https://typesense.org/docs/29.0/api/collection-alias.html) and the unversioned suggestion collection. Leave out disabled collections. Use the returned key value as **Search-Only API Key**. If multiple stores share a key, explicitly include the names each store needs.

## Indexing

| Setting | Default | Effect |
| --- | --- | --- |
| Batch Size | 200 | Maximum documents in an import batch. Product indexing also loads products and their children in batches. |
| Indexing Request Timeout | 120 | Seconds a single request of a rebuild or a partial update may take in total, from connecting to the last byte of the answer: the import of a batch, deleting documents, creating or deleting a collection, writing a synonym or a merchandising rule, switching an alias. A request that takes longer is sent once more. A proxy in front of Typesense needs a read timeout above this value, and MySQL’s `wait_timeout` should be above twice this value. See [full rebuilds](indexing.md#full-rebuilds). |
| Enable Product Indexing | Yes | Index products for this store view. |
| Enable Category Indexing | Yes | Index active categories under the store’s root. |
| Enable CMS Page Indexing | Yes | Index pages assigned to this store view or all stores. |
| Enable Search Suggestions | Yes | Provision a suggestion collection and a Typesense 29 analytics rule per store. See [search suggestions](indexing.md#search-suggestions). |
| Suggestion Limit | 1000 | Maximum popular terms in the collection and upper bound for seeding. |
| Suggestion Minimum Count | 3 | Minimum count for a term to appear in autocomplete or popular searches. |
| Suggestion Maximum Length | 60 | Longer terms are filtered out and removed during pruning. |
| Blocked Suggestion Words | — | One case-insensitive substring per line. The list is also visible in the storefront configuration. |
| Suggestion Check Schedule | `20 * * * *` | Magento cron checks new terms at minute 20 of each hour. |
| Additional Attributes to Index | — | Add [product attributes](#additional-attributes-to-index) to the schema. Reindex products. |
| Exclude Out-of-Stock Products | No | Omit unsalable products, including grouped products with no salable child. Reindex products after changing this setting. |
| Sales Count Period (Days) | 0 | All time, or a rolling window of store bestseller statistics. Parents include child sales. Refresh **Reports → Refresh Statistics** or let cron run, then reindex products. |
| Zero-Downtime Reindexing | Yes | Build a new collection and switch the alias on success. See [full rebuilds](indexing.md#full-rebuilds). |
| Enable Cron Reindexing | No | Schedule a full rebuild. |
| Cron Schedule | `0 2 * * *` | Run the scheduled rebuild daily at 02:00. |
| Use Message Queue | No | Send Magento indexer work and the scheduled full rebuild to [the queue consumers](indexing.md#queue-and-cron). The Typesense CLI runs directly. |
| Refresh Variants on Review Changes | No | Also refresh the variants of a reviewed product. Enable when variants are indexed and show their parent's rating through a custom review resolver. See [Magento indexers](indexing.md#magento-indexers). |

### Schema changes

For a change marked **Reindex**, run `bin/magento typesense:reindex --entity=product`. Keep **Zero-Downtime Reindexing** on for changes to fields, stemming, infix matching or embeddings. In-place rebuilds reuse the existing schema. If you have to recreate an in-place collection, plan for search downtime.

After a schema change, the module clears cached field names and full pages that contain obsolete search parameters. Clean the full-page cache after changing settings embedded in a page without a reindex.

## Recommended Sort

The weighted average of the active signals becomes `recommended_score`, from 0 to 10,000. With all weights at zero, products have no score. Reindex after changing these weights. You can [supply more signals](extending.md#recommended-sort-signals).

| Setting | Default | Effect |
| --- | --- | --- |
| New Products Weight | 0 | Weight of the new-product flag from the product’s “Set Product as New” dates. |
| Discount Weight | 0 | Weight of the percentage discount from regular to final price. |
| Rating Weight | 0 | Weight of the rating summary. |
| Sales Weight | 0 | Weight of sales relative to the full-score threshold. |
| Sales Count for Full Score | 100 | Sales needed for the maximum sales contribution. |

## Search

These settings apply to product searches in autocomplete, the results page and enabled category listings. See [schema changes](#schema-changes) before changing indexed fields.

| Setting | Default | Effect |
| --- | --- | --- |
| Enable Typo Tolerance | Yes | Sets `num_typos` to 2 when enabled and 0 otherwise. |
| Enable Highlighting | Yes | Highlight matched text in autocomplete. |
| Enable Query Suggestions | Yes | The 1.0 header uses **Enable Search Suggestions** under Indexing and **Query Suggestions Count** under Autocomplete. This field has no effect on that header. |
| Pre-swap Search Checks | Empty | [Test up to 25 queries](indexing.md#search-checks-before-a-swap) before switching a store’s product alias. |
| Block Replacement on Failed Search Checks | No | Keep the current alias if a check fails. The first build still goes live. |
| Text Match Type | Max Weight | Combine field scores with `max_weight`, `max_score` or `sum_score`. |
| Searchable Attributes | name 10, sku 9, description 1 | Set `query_by` and `query_by_weights`. Unindexed fields drop out. An empty list falls back to `name`. Child names and SKUs are always searchable. |
| Drop Tokens Threshold | 0 | Drop query words below this result count. Zero disables dropping. |
| Typo Tokens Threshold | 1 | Try typo corrections when exact matches produce fewer results. |
| Minimum Word Length for 1 Typo | 5 | Shortest word eligible for one typo. |
| Minimum Word Length for 2 Typos | 8 | Shortest word eligible for two typos. |
| Prioritize Exact Matches | Yes | Send `prioritize_exact_match`. |
| Split/Join Words | Fallback | Match “smart watch” to “smartwatch” with `fallback`, `always` or `off`. |
| Enable Prefix Search | Yes | Treat the last query word as a prefix. |
| Exhaustive Search | No | Consider all token variants. This can improve recall on small catalogs at the cost of more search work. |
| Enable Infix Search | No | Match inside words. Reindex. |
| Infix Search Fields | name | Enable infix matching on these fields only. Reindex. |
| Infix Search Mode | Fallback | `fallback` tries infix when regular search finds nothing. `always` combines both. |
| Enable Stemming | Yes | Stem names, descriptions, category text and decompounded names. Category paths and product type stay exact. Reindex. |
| Additional Stemmed Fields | — | Also stem selected fields such as SKU while stemming is on. Stemmed facets can match word variants. Reindex. |
| Show Direct Matches First | Yes | On each relevance-sorted page, rank direct matches above synonym-only hits. Adds one search to the results or autocomplete request. |
| Enable Server-Side Search Cache | Yes | Ask Typesense to cache identical requests. [Suggestion counts](indexing.md#search-suggestions) can be lower with caching. |
| Search Cache TTL (seconds) | 300 | Lifetime of cached search results. |
| Boosting Rule Text Match Buckets | 10 | Number of relevance buckets for [boosting rules](merchandising.md#boosting-rules). |
| Recommended Score as Relevance Tie-Break | No | Use `recommended_score` after text and boost ranking when there is no position sort. Combining stock priority and boosts leaves no free sort slot for the score. |
| German Decompounding | No | Index `name_decompounded` with compound suffixes, e.g. “Treppensackkarre”, “Sackkarre”, “Karre”. Reindex **before** adding “Name (decompounded)” to Searchable Attributes. |
| Never Split Words Of | — | Keep words in this attribute intact, e.g. product line names. Reindex. |

## Instant Search Result Page

| Setting | Default | Effect |
| --- | --- | --- |
| Enable Instant Search | Yes | Replace Magento’s search results page. |
| Products Per Page | 12 | Default page size. |
| Product Tile Attributes | — | Show selected indexed fields on product cards. |
| Sort Options | Relevance, price ascending and descending, newest | Ordered list of [customer sort options](#sort-options). |
| Facet Filters | — | Show indexed attributes, price, availability and newness. The [category facet](storefront.md#category-facet) comes first automatically. Search results respect “Use in Search Results Layered Navigation”. |
| Facet Types | — | Select a dropdown with optional value search, a checkbox for Yes/No fields or the price slider. Equal prices hide the slider. |
| Show Out-of-Stock Products Last | Yes | Prepend `in_stock:desc` to the selected sort. |
| Replace Category Pages | No | Use Typesense for category product lists. Static-block-only pages keep their content. |
| Cacheable Search Page | Yes | Cache the page shell and log search terms from the browser. |
| Image Type | `category_page_grid` | Magento image ID for the resized `image_url`. |
| Image Width | 300 | Width attribute on tile images, in pixels. |
| Image Height | 300 | Height attribute on tile images, in pixels. |
| No Results: Suggested Products Category ID | — | Offer products from this category when a search has no hits. |
| Show Suggested Products on Category Pages | Yes | Show paged suggestions on empty category listings too. |
| SEO Text Selector | `.page-bottom .category-description` | Hide this element after the first page of a category. |

## Autocomplete

| Setting | Default | Effect |
| --- | --- | --- |
| Enable Autocomplete | Yes | Show a dropdown below the search input. |
| Product Suggestions Count | 6 | Maximum product hits. |
| Category Suggestions Count | 3 | Maximum category hits. |
| CMS Page Suggestions Count | 2 | Maximum CMS page hits. |
| Query Suggestions Count | 4 | Maximum matching search terms. Zero removes this section. |
| Group Products By | — | Return one product per value of this faceted field. Non-faceted fields are ignored. |
| Product Meta Line Fields | — | Comma-separated fields for the [line under a product name](storefront.md#meta-lines). |
| Show Cross-Sells of the Top Hit | No | Show [cross-sells](storefront.md#cross-sells) for the first product. |
| Cross-Sell Count | 4 | Maximum cross-sell cards. |
| Cross-Sell Fallback Attribute | — | Fill remaining slots with products sharing a value. Empty or unindexed attributes disable this fallback. |
| Cross-Sell Fallback Sort | `sales_count:desc` | Typesense sort order for fallback products. |
| Cross-Sell Meta Line Fields | — | Fields for the line below a cross-sell product name. |
| Popular Searches Count | 0 | Show popular terms on focus, including with empty input. Zero disables them. |

## Merchandising

| Setting | Default | Effect |
| --- | --- | --- |
| Enable Query Merchandiser | No | Apply [query rules](merchandising.md#query-merchandiser) that pin or hide specific products for a search term. |

## Tracking

| Setting | Default | Effect |
| --- | --- | --- |
| Push GA4 Events to the dataLayer | No | Translate [storefront events](storefront.md#ga4-datalayer) into GA4 list views, item selections, suggestion clicks, sorting and filtering events. |

## Semantic and hybrid search

With hybrid or conversational search enabled, Typesense generates an `embedding` from the selected text fields. Reindex products after enabling either feature or changing the embedding model or source fields. Magento logs a warning for source fields missing from the text schema.

| Setting | Default | Effect |
| --- | --- | --- |
| Embedding Model | `ts/all-MiniLM-L12-v2` | Model used by Typesense. Choose a suitable model for your catalog language, e.g. `ts/multilingual-e5-small` for multilingual search. |
| Embedding Source Fields | name, description | Indexed text used to generate vectors. |
| Enable Hybrid Search | No | Combine keyword and vector matches in autocomplete and on the search results page. |
| Hybrid Search Alpha | 0.3 | Vector weight from 0 (keyword only) to 1 (vector only). |
| Hybrid Search Distance Threshold | — | Omit more distant results. An empty value imposes no cutoff. |

Test the distance threshold with unrelated queries. Without a cutoff, the nearest vectors can produce results even for poor matches, which also affects suggestion pruning.

The storefront waits for the live `embedding` field before sending vector queries. It excludes vectors from product hits. Facet requests for a typed query follow the hybrid search. Category pages, wildcard searches, direct-match checks and suggested products on empty pages use keyword search.

## Conversational search

The **Conversational Search (AI)** group controls answers above the results. Each store view has its own conversation model and history collection. Saving the configuration synchronizes the model with Typesense. Check [Typesense’s conversational search requirements](https://typesense.org/docs/29.0/api/conversational-search-rag.html) before enabling it. Queries and product context can reach the configured model provider.

| Setting | Default | Effect |
| --- | --- | --- |
| Enable Conversational Search | No | Generate answers using indexed products. Reindex to add embeddings. |
| OpenAI API Key | — | Key supplied to the Typesense conversation model. |
| OpenAI Model | `openai/gpt-4o-mini` | Model used to generate answers. |
| System Prompt | Shopping assistant prompt | Limits answers to the supplied context and asks for product names and prices. See [the full prompt](../etc/config.xml). |
| Conversation TTL (seconds) | 86400 | Conversation history retention in seconds. |

## Product Recommendations

| Setting | Default | Effect |
| --- | --- | --- |
| Enable Recommendations | No | Display similar products on product pages. The module requires conversational search and indexed embeddings. |
| Number of Products | 8 | Maximum recommendations per product. |

## Configurable attributes

### Additional attributes to index

Select attributes under **Indexing → Additional Attributes to Index** and reindex products. The picker groups attributes by input type and shows the label and code. Core fields such as name, SKU, price, description, URL, images and categories are already present.

Each additional attribute is a `string[]`. Select and multiselect attributes use store-view labels. Grouped, configurable and bundle products combine their own values with those of enabled children assigned to the website, regardless of child visibility. A color on a child therefore contributes to the parent’s color facet.

The indexer loads children once per product batch. It stores their names and SKUs in `children_text`. Give “Child Products” its own search weight or it inherits the weight of `name`, falling back to the lowest weight when name is absent.

### Product tile attributes

Under **Instant Search Result Page → Product Tile Attributes**, choose which of the additional indexed attributes to display on search and category tiles.

### Sort options

Under **Instant Search Result Page → Sort Options**, choose the options and their display order per store view.

| Option | Order |
| --- | --- |
| Relevance | Typesense relevance or [category positions](storefront.md#category-page) |
| Price | Low to high or high to low |
| Newest | Most recently created first |
| Name | A–Z or Z–A |
| Best Selling | Sales count |
| Top Rated | Rating summary |
| Most Reviewed | Review count |
| Recommended | Highest [recommended score](#recommended-sort) first. Also available as a category default. |
| Attribute | Ascending or descending for attributes with **Used for Sorting in Product Listing** enabled |

An attribute sort adds a single-valued `<code>_sort` field and includes the attribute in the index. Reindex products after adding it. Decimal and integer attributes, and options whose labels are all numeric with an optional unit (e.g. “0,7 l”), sort as floats. Other values sort as strings.

A composite product without its own value uses the lowest child value. A multiselect uses its lowest value. Missing values sort last in either direction. The storefront uses the store label and adds the direction when both are available. Categories respect **Available Product Listing Sort By**. Choosing the attribute code as **Default Product Listing Sort By** selects the ascending option.
