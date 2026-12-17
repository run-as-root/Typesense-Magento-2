# Hyvä storefront

[Installation](../README.md#installation) · [Settings](configuration.md) · [Autocomplete](#autocomplete) · [Listings](#storefront-listing) · [Tile API](#tile-api-for-theme-overrides) · [Events](#window-events)

The storefront uses Alpine.js and a public [search-only key](configuration.md#search-only-key-scope) to query Typesense from the browser. Templates register inline scripts with `HyvaCsp` and use CSP-compatible Alpine components. Render document text with `x-text` and bind attributes explicitly.

On the first `getClient()` call, `js/client-loader.phtml` loads the Typesense JavaScript client from jsDelivr with a Subresource Integrity hash. The [CSP allowlist](../etc/csp_whitelist.xml) includes `cdn.jsdelivr.net`. When troubleshooting an empty listing, check the script request as well as `multi_search` in the browser.

## Customer group prices

The shared product index uses guest prices in the store’s default display currency. The storefront converts them to the selected currency. For groups with negotiated prices, select **General Settings → Hide Search Prices for Customer Groups** at the appropriate store scope. Clear full-page caches after changing this setting.

Selected groups see products without prices in autocomplete, cross-sells, recommendations, search results and category listings. Price filters and price sorting are hidden. Magento shows the customer’s price on the product page. Magento’s HTTP customer group context keeps the cached listing configuration separate for each group. Custom themes should respect `showPrices` too.

This setting controls presentation. All fields in the shared index remain public. Keep negotiated prices out of extra attributes and document observers.

## Hyvä Tailwind CSS

1. From the Magento root, run `bin/magento hyva:config:generate`. Check that `app/etc/hyva-themes.json` lists `vendor/run-as-root/magento2-typesense` or the symlinked extension directory. The module [registers with Hyvä](https://docs.hyva.io/hyva-themes/working-with-tailwindcss/registering-a-module-for-tailwind-compilation.html) through `hyva_config_generate_before`.
2. Check that the theme’s `web/tailwind/hyva.config.json` includes the module in the build. From the theme’s `web/tailwind` directory, install its dependencies and run `npm run build`.
3. Deploy updated static assets and clean the page cache. Rebuild whenever the module’s templates change.

Tailwind v4 themes generate `generated/hyva-source.css` with a module `@source` and an import for `view/frontend/tailwind/tailwind-source.css`. Tailwind v3 themes merge `view/frontend/tailwind/tailwind.config.js` through `@hyva-themes/hyva-modules`.

## Autocomplete

The `typesense_autocomplete` handle replaces Hyvä’s `header-search` template with `search/form-mini.phtml`, including when Hyva_SmileElasticsuite is present. One multi-search request returns suggestions, products, categories and CMS pages. The dropdown supports highlighted matches, keyboard navigation and a “See all” link. If the request fails, the dropdown closes and Enter still submits the search form.

The `typesenseHeaderSearch` Alpine component lives in `search/script/header-search.phtml`. Keep `<?= $block->getChildHtml('typesense_script') ?>` in any override of the form. You can move the following blocks within the component.

| Section (alias) | Block name | Default template |
|---|---|---|
| `typesense_script` | `typesense.autocomplete.script` | `search/script/header-search.phtml` |
| `typesense_suggestion` | `typesense.autocomplete.suggestion` | `search/autocomplete/suggestion.phtml` |
| `typesense_popular` | `typesense.autocomplete.popular` | `search/autocomplete/popular.phtml` |
| `typesense_product` | `typesense.autocomplete.product` | `search/autocomplete/product.phtml` |
| `typesense_crosssell` | `typesense.autocomplete.crosssell` | `search/autocomplete/crosssell.phtml` |
| `typesense_category` | `typesense.autocomplete.category` | `search/autocomplete/category.phtml` |
| `typesense_page` | `typesense.autocomplete.page` | `search/autocomplete/page.phtml` |
| `typesense_see_all` | `typesense.autocomplete.see-all` | `search/autocomplete/see-all.phtml` |

The header exposes these properties and argument-free methods to templates.

| State / method | Use |
|---|---|
| `isOpen`, `query`, `found`, `rows` | Dropdown state. `rows` are the arrow-key options (suggestions, products, categories, pages) |
| `sections.{suggestions,products,categories,pages}` | Each row in `x-for="row in sections.products"` exposes `key`, `id`, `name`, `url`, `segments`, `domId`, `imageUrl`/`hasImage`, `price`/`hasPrice`, `meta`/`hasMeta` |
| `rowSelected()`, `rowClasses()`, `rowPriceText()`, `rowMeta()`, `hasRowMeta()`, `activateRow()`, `onRowClick()` | Per `row` |
| `crossSells`, `hasCrossSells()` | Cross-sell cards (`x-for="card in crossSells"`), same fields as product rows |
| `cardPriceText()`, `cardMeta()`, `hasCardMeta()`, `onCardClick()` | Per `card` |
| `popular`, `hasPopular()`, `onPopularClick()` | Each chip in `x-for="chip in popular"` exposes `key`, `name`, `url` |
| `hasSuggestions()`, `hasProducts()`, `hasCategories()`, `hasPages()` | Section visibility |
| `isIdle()`, `hasSearched()` | No query searched yet (e.g. the empty input with only popular searches) and its opposite |
| `foundText()`, `hasFound()`, `hasNoProducts()`, `noResultsText()`, `seeAllText()`, `seeAllUrl()`, `onSeeAllClick()` | "N results", "See all (N)" and the no-results line |
| `onInput`, `onFocus`, `onKeydown`, `onSubmit`, `close`, `focusInput`, `ariaExpanded`, `activeDescendant` | Input and form bindings |

### Meta lines

Set **Product Meta Line Fields** or **Cross-Sell Meta Line Fields** to show values below a product name, e.g. “Daypack · 24 l · Blue”. Empty values drop out, lists contribute their first value and decimal values lose trailing zeros. Use `categories` for the first assigned category or `categories.lvl0`, `categories.lvl1` and `categories.lvl2` for the last name in a path at that depth. The component adds the fields to `include_fields`. Index additional attributes first.

### Cross-sells

Enable **Show Cross-Sells of the Top Hit** to request “Goes well with” cards after the first results appear. Magento link positions determine the order. The component keeps in-stock, catalog-visible products and removes products already in the results. A fallback attribute can fill empty slots with similar products, sorted by `sales_count:desc` by default.

The browser caches identical card requests for the page. A failed request hides the cards. The indexer loads `crosssell_ids` in batches, watches `catalog_product_link` for changes and reads sales counts from Magento’s bestseller statistics.

### Popular searches

Set **Popular Searches Count** above zero and provision [suggestions](indexing.md#search-suggestions). The first focus requests popular terms once per page. They appear alongside results and on their own when the query is shorter than the minimum length.

## Instant search page

The `typesense_search_result` handle replaces `/catalogsearch/result` when instant search is enabled. With **Cacheable Search Page** on, the module serves a cacheable shell for listing parameters and logs the term from the browser through `catalogsearch/searchTermsLog/save`. Magento search-term redirects still work.

If ElasticSuite remains installed, its `search_term_and_single_result_redirect` plugin can run another query and redirect to a single product before the Typesense listing loads. Turn off `smile_elasticsuite_catalogsearch_settings/catalogsearch/redirect_if_one_result` for affected stores.

## Category page

Enable **Replace Category Pages** to use the `typesense_category_search` handle. The browser requests catalog-visible products matching `category_ids` or the [virtual rule](merchandising.md#virtual-categories). Anchor categories include their subtree.

The position sort uses `category_position_<id>:asc`, followed by any category boosts. Stock priority can precede both. The indexer loads positions from `catalog_category_product` in batches. Products inherited by an anchor category use the lowest child-category position plus 10,000. Changes to product assignments or positions reach the index through the corresponding Magento materialized view.

Until the live schema has the category’s sortable field, the listing falls back to relevance. A versioned rebuild that changes the field list invalidates cached schema information and affected full pages.

### Filters per category

Use **TypeSense Filters** on the category edit page to set **Always hidden**, **Always shown** or **Auto**. Both visible modes require facet values. The module applies no minimum coverage threshold. These global settings affect category listings only, and the Category facet remains available.

The module reads `run_as_root_typesense_category_facet` when rendering the page. Saving the category clears its cached pages without a reindex. You can [import the settings from ElasticSuite](merchandising.md#category-filters).

### Category facet

Search results show active children of the store root. Category pages show active children of that category. Options use store-view names and category position order. The facet hides options that would match no products or the entire result set, but keeps selected options. With no active children it disappears.

`CategoryFacetResolver` supplies allowed values and a dedicated facet limit. The browser accepts the listed IDs via `cat`. For example, `?cat=12|15` matches either category. The index contains only the store’s category tree. The hierarchical `categories.lvl0`, `categories.lvl1` and `categories.lvl2` fields remain available for custom facets or feeds.

## Storefront listing

When a listing request fails, **Retry search** repeats it with the current query, filters, sorting and page. The button is disabled while loading. A manual retry loads a failed Typesense client script again immediately. A missing `listing-core.js` triggers a reload of the same URL. Rule-based categories keep their Typesense filters throughout recovery. An empty successful search shows the normal no-results content.

The `typesense_listing` handle renders `typesenseListing` in `listing/listing.phtml`. Override a slot in layout XML or copy its template under `RunAsRoot_TypeSense/templates/` in your theme.

```xml
<referenceBlock name="typesense.listing.tile.price" template="Vendor_Module::listing/tile/price.phtml"/>
```

| Slot (alias) | Block name | Default template |
|---|---|---|
| `filters` | `typesense.listing.filters` (container) | `listing/filters/bar.phtml` with `skeleton`, `drawer`, `active-filters` |
| drawer children | `typesense.listing.filters.{sorting-mobile,category,dropdown,slider,checkbox}` | `listing/filters/*.phtml` (arguments `visible_values`, `group_label`) |
| `toolbar` | `typesense.listing.toolbar` (container) | `listing/filters/sorting.phtml`, `listing/filters/page-size.phtml` |
| `ai-answer` | `typesense.listing.ai-answer` | `listing/ai-answer.phtml` |
| `products-count` | `typesense.listing.products-count` | `listing/products-count.phtml` |
| `loading-overlay` | `typesense.listing.loading-overlay` | `listing/loading-overlay.phtml` |
| `grid` | `typesense.listing.grid` with `skeleton` (`placeholder_count`, default 8) and `tile` | `listing/grid.phtml`, `listing/skeleton.phtml` |
| tile slots | `typesense.listing.tile.{image,badges,wishlist,rating,price,variants,actions}` | `listing/tile/*.phtml` |
| `no-results` | `typesense.listing.no-results` with its own `tile` tree (`typesense.listing.no-results.tile.*`) | `listing/no-results.phtml` |
| `pagination` | `typesense.listing.pagination` | `listing/pagination.phtml` |
| `script` | `typesense.listing.script` (+ `.events`, `.getters`, `.extras`, `.filters.*`, `.tile`, `.tile.requests`) | `listing/script.phtml`, `listing/script/*.phtml`, `listing/script/filters/*.phtml`, `listing/tile/script*.phtml` |
| `json-ld` | `typesense.listing.json-ld` | `listing/json-ld.phtml` (ItemList on category pages) |

The Alpine components for filters and sorting live under `listing/script/filters/`. The parent block `typesense.listing.script` renders their script slots. The listing eagerly loads the first four images by default, configurable via `eager_load_images_count`. The deferred `listing-core.js` provides URL handling, facet counts and GA4 item formatting.

Child components read the `typesense-state` window event through `typesenseListingState()`. They dispatch changes back to the listing, which owns browser history. The URL uses `q`, `page`, `sort`, `limit`, `price` and one parameter per facet. Multiple values use `|`. The listing also reads `%7C` as the separator, because mail clients and chats encode shared links. A pipe inside a value is written as `%257C`. The listing accepts Magento’s `p` as a fallback for `page` and clamps invalid pages. Unrelated URL parameters survive listing changes.

### Tile API for theme overrides

Use these argument-free methods in a theme override with Alpine CSP bindings such as `x-text="shortDescription"`. Child methods read `child` from the enclosing `x-for` scope.

The tile root (`listing/tile/tile.phtml`, `x-data="typesenseTile"`) reads two optional data attributes during initialization.

| Attribute | Default | Effect |
|---|---|---|
| `data-visible-variants` | all children | How many child rows `visibleVariants()` returns before the rest go into a variants panel |
| `data-notify-hash-prefix` | `notify-` | Prefix of the stock alert anchor in `notifyUrl()`/`childNotifyUrl()` |

The following methods and properties belong to `typesenseTile`.

| Method / state | Returns |
|---|---|
| `labels()`, `hasLabels()` | `labels` as strings (`[]` when absent or not an array) |
| `shortDescription()`, `hasShortDescription()` | `short_description` as trimmed plain text. Parsed with `DOMParser` and read as `textContent`, so entities are decoded and markup is never inserted |
| `stockText()` | `stock_text` when non-empty, else the translated "Out of stock" |
| `notifyUrl()` | Product URL + `#` + prefix + id of the first child with `in_stock: false`, else of the first child, else of the product |
| `visibleVariants()`, `hasMoreVariants()` | The first `data-visible-variants` children, and whether there are more |
| `variantsPanelOpen` (state), `isVariantsPanelOpen()`, `openVariantsPanel()`, `closeVariantsPanel()`, `toggleVariantsPanel()` | Panel state. Bind `@keydown.escape.window` and `@click.outside` to `closeVariantsPanel` |
| `totalQty()`, `hasTotalQty()` | Sum of quantities sent to the cart, including fractional quantities rounded up to each child’s `qty_increment` |
| `totalPriceText()` | `hyva.formatPrice` of Σ quantity × child `final_price`. `''` when prices are hidden |
| `showTotal()` | `showPrices` is on and the tile has variants |
| `isAddedToCart` (state) | `true` for 1.5 s after a successful add to cart. Reset when a new add starts |
| `sizeParts()` (child) | The parts of the child name after the first ` - ` (`"Gin - 0.5 l - 40 %"` → `["0.5 l", "40 %"]`) |
| `childPanelInputId()` (child) | `childInputId()` + `-panel`, for a panel that repeats the visible rows |
| `isChildQtyEmpty()` (child) | The child's quantity is 0, e.g. for `:disabled` on a minus button |
| `hasChildBasePrice()`, `childBasePrice()` (child) | `children[].base_price` as it is. Hidden when prices are hidden |
| `childStockText()` (child) | `children[].stock_text` when non-empty, else "Out of stock" |
| `childNotifyUrl()` (child) | Product URL + `#` + prefix + child id |

The listing, sorting and filter components also expose helpers for theme overrides.

| Component | Method / state | Returns |
|---|---|---|
| `typesenseListing` | `firstItemNumber()`, `lastItemNumber()` | First and last item number of the current page for "Showing %1-%2 of %3". Both 0 without results |
| `typesenseSorting` | `selectSort()` | A native `<select @change="selectSort">` sends `typesense-sort-change` when the value differs from the current sort |
| `typesenseActiveFilters` | `priceRangeText()` | The price chip value without the "Price:" label |
| `typesenseFilterBar` | `filtersExpanded` (state), `toggleFiltersExpanded()`, `isFilterContentVisible()` | A filter block collapsible below `md` and always visible from `md` |

### Optional document fields

The module indexes `short_description` by default. To supply the other optional fields below, use [product document and schema observers](extending.md#php-events). The tile methods fall back to their defaults when a field is missing.

| Field | Type | Use |
|---|---|---|
| `labels` | `string[]` | Product labels (`labels()`) |
| `short_description` | `string` | Indexed by the module (tags stripped, entities kept) |
| `stock_text` | `string` | Out-of-stock text of the product (`stockText()`) |
| `children[].base_price` | `string` | Preformatted base price per child, e.g. "EUR 20.00 / l" (`childBasePrice()`) |
| `children[].stock_text` | `string` | Out-of-stock text of a child (`childStockText()`) |

Add document values through `run_as_root_typesense_product_document_build_after` and top-level field definitions through `run_as_root_typesense_product_schema_fields`. A duplicate definition is dropped with a warning. Fields inside the unindexed `children` array need no separate declaration.

Grouped tiles require a product collection created with `enable_nested_fields: true` for `children` (`object[]`). After a schema change, run a [versioned product reindex](indexing.md#full-rebuilds). It also adds category paths, category positions, cross-sell IDs and the fields needed for price and stock filters.

### JSON config

Each listing renders its config as JSON in `<script type="application/json" data-typesense-listing-config>` (`ListingConfigViewModel::getJsonConfig()`). A plugin on the view model can change this configuration.

| Key | Content |
|---|---|
| `connection` | `host`, `port`, `protocol`, `apiKey` (search-only key) of the browser-side node |
| `productCollection` | Store's product alias, e.g. `rar_product_de` |
| `context`, `categoryId`, `listName` | `search` or `category`, the category id, the GA4 list name (category name or "Search Results") |
| `baseFilter` | `filter_by` every search starts from (category ids or virtual rule, visibility) |
| `facets` | `[{field, label, type, searchable, boolean, numeric, param?, values?, maxValues?}]`. `type` is `dropdown`, `checkbox`, `slider` or `category`, `numeric` is `int32`/`int64`/`float` or `false`. `param` is the URL key (else `field`), `values` (`[{value, label}]`) the only values offered and accepted, in that order and with those labels, and `maxValues` the facet's own `max_facet_values` (it then always gets its own search) |
| `maxFacetValues` | `max_facet_values` sent to Typesense (50) |
| `sortOptions`, `defaultSort` | `[{label, value}]` (`value` is a Typesense `sort_by`, `''` = relevance) and the category's default |
| `limits`, `perPage` | Page sizes from the catalog grid settings and the default |
| `inStockFirst` | Prepend `in_stock:desc` to every sort |
| `requestParams`, `cacheParams`, `relevanceSortBy`, `directMatchesFirst` | Search parameters, cache options, boosting-rule sort and direct-match ranking (see [Search](configuration.md#search)) |
| `conversationalSearch` | `{enabled, modelId}` |
| `currencyCode`, `currencyRate`, `locale`, `showPrices`, `showRatings` | Prices use the rate from the store’s default display currency to the shopper’s currency. `showPrices` follows `ListingConfigViewModel::canShowPrices()` |
| `addToCartUrl`, `wishlistEnabled`, `wishlistAddUrl`, `wishlistUrl` | Tile actions (POST with form key) |
| `imageWidth`, `imageHeight`, `noResultsCategoryId`, `seoTextSelector` | See [Instant Search Result Page](configuration.md#instant-search-result-page) |

The header search reads `<script type="application/json" data-typesense-autocomplete-config>` from `AutocompleteConfigViewModel`. It includes collections, counts, `minQueryLength`, `searchUrl`, `groupBy`, highlight and price settings, `productFields` (`include_fields`, with the meta line fields, `crosssell_ids` and the fallback field), `productMetaFields`, `crossSellCount` (0 when off), `crossSellFallbackField`, `crossSellFallbackSortBy`, `crossSellMetaFields` and `popularSearchCount` (0 without a suggestion index).

### Window events

The listing and the header search dispatch these `CustomEvent`s on `window`. Listen to these events to track storefront interactions.

| Event | When | `detail` |
|---|---|---|
| `typesense:results` | After every rendered result | `{context, listName, page, stateKey, items, documents}`. `items` are GA4 items (`item_id` = SKU, `item_name`, `price` when shown and > 0, `index`, `item_list_name`), `stateKey` the serialized URL state |
| `typesense:select-item` | Shopper clicks a tile link | `{item, index, listName, document}` |
| `typesense:suggestion-click` | Shopper clicks a header-search row | `{type, term, name, url, index, item?, document?}`. Types include `product`, `crosssell`, `category`, `page`, `suggestion`, `popular` and `see_all`. Only product and cross-sell clicks include `item` and the requested document fields. For “See all”, `name` contains the term. |
| `typesense:autocomplete-results` | A header search shows products | `{term, items, documents}`. `items` contains GA4 items and `documents` contains the requested `productFields` in the same order. |
| `typesense:no-results-suggestions` | A listing without results shows its suggested products | `{items, documents, listName}`. `listName` is `no_results_suggestions` |
| `typesense:sort-change` | Shopper changes the sort | `{context, listName, sort, previous}` |
| `typesense:filter-change` | Shopper adds or removes filters | `{context, listName, added, removed}` with `{field, value}` entries (price as `min-max`) |

### GA4 dataLayer

Enable **Push GA4 Events to the dataLayer** to map storefront events to `window.dataLayer`. The template `tracking/ga4.phtml` pushes `{ecommerce: null}` before each event.

| Event | dataLayer push |
|---|---|
| `typesense:results` | `{event: 'view_item_list', ecommerce: {item_list_name, items}}`, once per listing state, never for empty results |
| `typesense:select-item` | `{event: 'select_item', ecommerce: {item_list_name, items: [item]}}` |
| `typesense:suggestion-click` | `{event: 'search_suggestion_click', search_term, suggestion_type, suggestion_name, suggestion_url (path only), index, ecommerce?: {item_list_name: 'search_suggestions', items}}` |
| `typesense:sort-change` | `{event: 'sorting_interaction', sorting_option}` (`relevance` for the default) |
| `typesense:filter-change` | `{event: 'filter_interaction', filter_type, filter_value}` per added filter, plus one with `filter_type: 'filter_deactivation'` when filters were removed |

Projects with their own item shape leave the setting off and listen to the window events.
