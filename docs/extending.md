# Extending Typesense

This module has extension points for adding fields to the product document and the schema, for exposing them in search, facets and sorting, and for adding behaviour to the storefront components. None of them needs a class rewrite or a plugin.

- [Custom entity indexers](#custom-entity-indexers)
- [PHP events](#php-events)
- [DI arguments](#di-arguments)
- [Frontend component extensions](#frontend-component-extensions)
- [Window events](#window-events)
- [Example: a `uvp_price` field](#example-a-uvp_price-field)

## PHP events

All events are dispatched through Magento's event manager. The event names are constants on `ProductDataBuilder` and `ProductSchemaProvider`.

Register the observers in your module's global `etc/events.xml`, not in an area file such as `etc/frontend/events.xml` or `etc/adminhtml/events.xml`. Indexing runs in the cron, CLI, admin and queue consumer contexts, and the schema is also read on storefront requests. An observer registered for one area only makes the schema or the documents differ between them.

Events that pass a `transport` hand you a `Magento\Framework\DataObject`: read the current value with `getData()`, write the changed value back with `setData()`.

### `run_as_root_typesense_product_document_build_after`

`ProductDataBuilder::EVENT_DOCUMENT_BUILD_AFTER`. Dispatched once per product document, after the core document and the additional attributes are built.

| Key         | Type                             | Description                                         |
|-------------|----------------------------------|-----------------------------------------------------|
| `product`   | `Magento\Catalog\Model\Product`  | The product the document is built for.              |
| `store_id`  | `int`                            | The store the document is built for.                |
| `transport` | `Magento\Framework\DataObject`   | `document` holds the document array.                |

An observer may add, change or remove any key of `document`. Guarantees:

- The core `id` is always restored after the event, so an observer cannot change or drop it.
- German decompounding runs after the event, on the `name` an observer left in the document.
- A field you add must exist in the schema, see `run_as_root_typesense_product_schema_fields`.
- A `document` that is not an array is ignored and a warning is logged; the product is indexed as built. Exclude products with `run_as_root_typesense_product_collection_load_before` instead.

### `run_as_root_typesense_product_schema_fields`

`ProductSchemaProvider::EVENT_SCHEMA_FIELDS`. Dispatched when the product schema is built.

| Key         | Type                           | Description                                              |
|-------------|--------------------------------|----------------------------------------------------------|
| `transport` | `Magento\Framework\DataObject` | `fields` holds a list of Typesense field definitions.    |

`fields` starts empty. Append field definitions as Typesense expects them (`['name' => 'uvp_price', 'type' => 'float', 'optional' => true]`). A field whose `name` already exists in the schema, or was added by an earlier observer, is dropped and a warning is logged. So is an entry that is not an array or has no non-empty string `name`; a `fields` value that is not an array is ignored as a whole. Change the schema, then reindex: a new field only exists in collections built after it was added. Without Zero-Downtime Reindex a full reindex reuses the existing collection, so delete the product collections first (`bin/magento typesense:collection:delete --entity=product --force`).

The event does not only fire while indexing. Storefront requests read the schema too (`FacetConfigBuilder` and `AutocompleteConfigViewModel` check that a configured field exists), so the event is also dispatched while category, search and header search blocks render. Keep the observer cheap (no queries, no remote calls) and deterministic: it must add the same fields on every call, or the storefront checks against fields the collection does not have.

### `run_as_root_typesense_product_category_data`

`ProductDataBuilder::EVENT_CATEGORY_DATA`. Dispatched per product before the category data is put into the document.

| Key         | Type                            | Description                                          |
|-------------|---------------------------------|------------------------------------------------------|
| `product`   | `Magento\Catalog\Model\Product` | The product the document is built for.               |
| `store_id`  | `int`                           | The store the document is built for.                 |
| `transport` | `Magento\Framework\DataObject`  | `category_data` holds the resolved category data.    |

`category_data` is an array with these keys, all of them required; an observer that changes it must keep every key. Category data without one of them as an array is ignored, a warning is logged and the resolved data is used:

| Key               | Type       | Description                                                                 |
|-------------------|------------|-----------------------------------------------------------------------------|
| `categories`      | `string[]` | Category names; also joined into `categories_text`.                         |
| `category_ids`    | `int[]`    | Ids of the categories the product is listed in, including anchor ancestors. |
| `categories.lvl0` | `string[]` | Category paths of level 0, for the hierarchical category facet.             |
| `categories.lvl1` | `string[]` | Category paths of level 1 (`Parent > Child`).                               |
| `categories.lvl2` | `string[]` | Category paths of level 2.                                                  |

An observer may change `category_data`, for example to add or remove categories a product is shown in. `category_ids` also decides which `category_position_<id>` sort fields the document gets (the "position" sort of category listings): one per id that has a Magento position for the product. Removing an id also removes the product's position in that category, and an id an observer adds has no position field.

### `run_as_root_typesense_product_collection_load_before`

`ProductDataBuilder::EVENT_COLLECTION_LOAD_BEFORE`. Dispatched once per batch, after the product collection is configured and before it is loaded.

| Key          | Type                                                              | Description                                                 |
|--------------|-------------------------------------------------------------------|-------------------------------------------------------------|
| `collection` | `Magento\Catalog\Model\ResourceModel\Product\Collection`          | The collection about to be loaded.                          |
| `store_id`   | `int`                                                             | The store the batch is built for.                           |
| `entity_ids` | `int[]`                                                           | The product ids of a partial reindex; empty for a full one. |

The collection already selects all attributes (`addAttributeToSelect('*')`), so a document observer can read any product attribute without loading it. An observer may modify the collection, for example to leave products out of the index:

```php
$observer->getData('collection')->addAttributeToFilter('exclude_from_search_index', [['null' => true], ['eq' => 0]]);
```

A product the collection leaves out is not indexed; on a partial reindex its existing document is deleted.

## DI arguments

Five classes take their extra values as constructor arguments: `SearchableAttributesProvider`, `FacetAttributeSource`, `FacetConfigBuilder`, `SortOptionPool` and `AutocompleteConfigViewModel`, each described below. Set them in `di.xml`.

### Searchable fields

`SearchableAttributesProvider` takes `extraFields` (`code => label`). The fields appear in the "Searchable Attributes" setting and take part in the weighted search fields. The field must exist in the document and be a string field in the schema.

```xml
<type name="RunAsRoot\TypeSense\Model\Search\SearchableAttributesProvider">
    <arguments>
        <argument name="extraFields" xsi:type="array">
            <item name="uvp_label" xsi:type="string">UVP Label</item>
        </argument>
    </arguments>
</type>
```

### Facet fields

`FacetAttributeSource` (the admin selection) and `FacetConfigBuilder` (the storefront label) both take `extraFacetFields` (`code => label`). Give both the same list.

The schema field must be declared with `'facet' => true`; the listing drops a facet whose field is not faceted. When a product attribute has the same code, its store label wins over the label given here, and its "Use in Search Results Layered Navigation" setting decides whether the facet shows on the search results page.

```xml
<type name="RunAsRoot\TypeSense\Model\Config\Source\FacetAttributeSource">
    <arguments>
        <argument name="extraFacetFields" xsi:type="array">
            <item name="uvp_price" xsi:type="string">UVP Price</item>
        </argument>
    </arguments>
</type>
<type name="RunAsRoot\TypeSense\Model\Listing\FacetConfigBuilder">
    <arguments>
        <argument name="extraFacetFields" xsi:type="array">
            <item name="uvp_price" xsi:type="string">UVP Price</item>
        </argument>
    </arguments>
</type>
```

### Sort options

`SortOptionPool` takes `extraOptions` (option key => option). Each option needs:

- `label`: the text of the option in the sort menu.
- `value`: the Typesense `sort_by` expression, for example `uvp_price:asc`.
- `code`: the Magento sort-by code the option stands for, that is the attribute code a category's sort settings use (`price`, `name`, `position`). Ascending and descending options of one attribute share it, as `price_asc` and `price_desc` share `price`.

The option key shows up in the "Sort Options" setting. An extra option cannot replace one of the fixed options.

The listing matches `code` against the category's sort settings:

- When a category restricts "Available Product Listing Sort By", only options whose `code` is in that list are offered, so add the code to the list of every category that restricts it. The admin list offers attributes with "Used for Sorting in Product Listing" set to Yes, so `code` must be such an attribute (here `uvp_price`) for the option to show on those categories.
- When a category's "Default Product Listing Sort By" is that code, the listing sorts by the option, preferring an ascending `value`.

```xml
<type name="RunAsRoot\TypeSense\Model\Listing\SortOptionPool">
    <arguments>
        <argument name="extraOptions" xsi:type="array">
            <item name="uvp_price_asc" xsi:type="array">
                <item name="label" xsi:type="string">UVP Price: Low to High</item>
                <item name="value" xsi:type="string">uvp_price:asc</item>
                <item name="code" xsi:type="string">uvp_price</item>
            </item>
        </argument>
    </arguments>
</type>
```

### Recommended sort signals

`recommended_score` (0 to 10000) is the weighted average of signals, each a value from 0 to 1. `RecommendedScoreCalculator` takes them in its `signals` argument; the item key is the signal code. To add one:

1. Implement `RunAsRoot\TypeSense\Model\Indexer\Product\Recommended\RecommendedSignalInterface`. `getValue()` gets the product, the document built so far (with `price`, `final_price`, `regular_price`, `is_new`, `sales_count`, `rating_summary`) and the store view; values outside 0 to 1 are clamped. A signal that throws is logged and counts as 0.
2. Register it as an item under `signals`.
3. Add a field `<code>_weight` to the group `recommended_sort` in your module's `etc/adminhtml/system.xml` (text, `validate-zero-or-greater`) and a default in `etc/config.xml`.

```xml
<type name="RunAsRoot\TypeSense\Model\Indexer\Product\Recommended\RecommendedScoreCalculator">
    <arguments>
        <argument name="signals" xsi:type="array">
            <item name="margin" xsi:type="object">Vendor\Module\Model\Recommended\MarginSignal</item>
        </argument>
    </arguments>
</type>
```

```xml
<system>
    <section id="run_as_root_typesense">
        <group id="recommended_sort">
            <field id="margin_weight" translate="label" type="text" sortOrder="60"
                   showInDefault="1" showInWebsite="1" showInStore="1">
                <label>Margin Weight</label>
                <validate>validate-zero-or-greater</validate>
            </field>
        </group>
    </section>
</system>
```

```xml
<default>
    <run_as_root_typesense>
        <recommended_sort>
            <margin_weight>0</margin_weight>
        </recommended_sort>
    </run_as_root_typesense>
</default>
```

### Header search product fields

The header search requests only the document fields it reads (`include_fields`). `AutocompleteConfigViewModel` takes `extraProductFields` (a list of document field names) to request more fields, for example for the `documents` of the `typesense:autocomplete-results` event. They are appended to the default fields; duplicates are dropped.

```xml
<type name="RunAsRoot\TypeSense\ViewModel\Frontend\AutocompleteConfigViewModel">
    <arguments>
        <argument name="extraProductFields" xsi:type="array">
            <item name="uvp_price" xsi:type="string">uvp_price</item>
        </argument>
    </arguments>
</type>
```

## Frontend component extensions

The product tile, the listing and the header search are Alpine components (`typesenseTile`, `typesenseListing`, `typesenseHeaderSearch`). A module adds methods or properties to them without overriding the template. Any inline script pushes a `{ component, extend }` entry onto `window.runAsRootTypesenseExtensions`:

- `component` is `tile`, `listing` or `headerSearch`.
- `extend(base)` receives the component's base object and returns an object with the members to add.

When Alpine initialises a component, `window.runAsRootTypesense.applyExtensions(component, base)` merges the returned members into it:

- Members are copied as property descriptors, so getters stay getters and are not evaluated at merge time.
- Entries are applied in registration order, and a later entry wins over an earlier one and over the base member of the same name.
- Entries for other components, and entries without an `extend` function, are skipped.
- An `extend()` that throws is reported with `console.error` and skipped, and one that returns no object is skipped; the remaining entries still apply.
- The registry is the `typesense.extensions` block (`extensions.phtml`). A theme that removes it gets the components without extensions.

Initialisation happens on `alpine:init`. Register your entry before that: an inline script rendered in the page (it runs before Alpine starts) is early enough, a script loaded later is not. An entry pushed after a component was built has no effect on it and raises no error. Queue by creating the array if it does not exist yet:

```js
window.runAsRootTypesenseExtensions = window.runAsRootTypesenseExtensions || [];
window.runAsRootTypesenseExtensions.push({
    component: 'tile',
    extend(base) {
        return {
            get uvpPriceText() {
                const price = Number(this.doc().uvp_price);
                return price > 0 ? price.toFixed(2) : '';
            },
        };
    },
});
```

On a Hyvä store with CSP the script must be registered, otherwise the browser blocks it. Put it in a template and call `registerInlineScript()`:

```php
<?php
declare(strict_types=1);

use Hyva\Theme\Model\ViewModelRegistry;
use Hyva\Theme\ViewModel\HyvaCsp;
use Magento\Framework\View\Element\Template;

/** @var Template $block */
/** @var ViewModelRegistry $viewModels */

/** @var HyvaCsp $hyvaCsp */
$hyvaCsp = $viewModels->require(HyvaCsp::class);
?>
<script>
    window.runAsRootTypesenseExtensions = window.runAsRootTypesenseExtensions || [];
    window.runAsRootTypesenseExtensions.push({
        component: 'tile',
        extend: () => ({
            get uvpPriceText() {
                const price = Number(this.doc().uvp_price);
                return price > 0 ? price.toFixed(2) : '';
            },
        }),
    });
</script>
<?php $hyvaCsp->registerInlineScript() ?>
```

Add the block to the `default` layout handle (or a handle your pages share), for example in the `before.body.end` container.

### Wrapping a base method

Because a later entry wins over the base member, an extension that returns `init()` replaces the component's own `init()`. To add to a base method instead, keep a reference to it and call it:

```js
window.runAsRootTypesenseExtensions = window.runAsRootTypesenseExtensions || [];
window.runAsRootTypesenseExtensions.push({
    component: 'listing',
    extend(base) {
        const baseInit = base.init;

        return {
            init() {
                baseInit.call(this);
                // Your own initialisation, with `this` being the component.
            },
        };
    },
});
```

`base` already holds the members of earlier entries, so `base.init` is the latest `init()` and the extensions chain.

### Using an added member in a theme template

With Alpine CSP, expressions in templates are limited to property and method names: no inline expressions, no arguments. A template refers to an added member by its name:

```html
<span x-show="uvpPriceText" x-text="uvpPriceText"></span>
```

Inside an extension, `this` is the component. The tile exposes `doc()` (the Typesense document of the tile) and `item` (the prepared hit); the listing exposes `hits`, `state` and `config`.

## Window events

The storefront components dispatch events on `window`, for tracking and analytics.

### `typesense:autocomplete-results`

Dispatched when a header search has completed and shows products.

The documents contain only the fields the header search requests (`include_fields`), not the whole indexed document. Add the fields your listener reads with the `extraProductFields` DI argument, see [Header search product fields](#header-search-product-fields). This applies to the `document` of `typesense:suggestion-click` as well.

| Detail key  | Description                                                              |
|-------------|--------------------------------------------------------------------------|
| `term`      | The searched term.                                                       |
| `items`     | The products as GA4 items.                                               |
| `documents` | The Typesense documents of the products, in the same order as `items`.   |

### `typesense:no-results-suggestions`

Dispatched when a listing without results has loaded its suggested products and shows at least one.

| Detail key  | Description                                                              |
|-------------|--------------------------------------------------------------------------|
| `items`     | The suggested products as GA4 items.                                     |
| `documents` | The Typesense documents of the products, in the same order as `items`.   |
| `listName`  | The GA4 list name, `no_results_suggestions`.                             |

### `typesense:suggestion-click`

Dispatched on a click on a suggestion row, product card or chip of the header search. The detail is `{type, term, name, url, index, item?, document?}`. `document` is the Typesense document of the clicked product, and is only present for product rows and cross-sell cards (like `item`). It holds only the requested fields, as for `typesense:autocomplete-results`.

```js
window.addEventListener('typesense:suggestion-click', (event) => {
    const {document} = event.detail;
    if (document) {
        // document.uvp_price, document.sku, ...
    }
});
```

## Example: a `uvp_price` field

A module `Acme_UvpPrice` adds a recommended retail price to the index and shows it in the product tile.

`etc/events.xml`:

```xml
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:Event/etc/events.xsd">
    <event name="run_as_root_typesense_product_schema_fields">
        <observer name="acme_uvp_price_schema" instance="Acme\UvpPrice\Observer\AddUvpPriceField"/>
    </event>
    <event name="run_as_root_typesense_product_document_build_after">
        <observer name="acme_uvp_price_document" instance="Acme\UvpPrice\Observer\AddUvpPriceToDocument"/>
    </event>
</config>
```

`Observer/AddUvpPriceField.php`:

```php
<?php

declare(strict_types=1);

namespace Acme\UvpPrice\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class AddUvpPriceField implements ObserverInterface
{
    public function execute(Observer $observer): void
    {
        $transport = $observer->getData('transport');
        $fields = $transport->getData('fields');
        $fields[] = ['name' => 'uvp_price', 'type' => 'float', 'optional' => true];
        $transport->setData('fields', $fields);
    }
}
```

`Observer/AddUvpPriceToDocument.php`:

```php
<?php

declare(strict_types=1);

namespace Acme\UvpPrice\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class AddUvpPriceToDocument implements ObserverInterface
{
    public function execute(Observer $observer): void
    {
        $product = $observer->getData('product');
        $uvpPrice = $product->getData('uvp_price');
        if ($uvpPrice === null) {
            return;
        }

        $transport = $observer->getData('transport');
        $document = $transport->getData('document');
        $document['uvp_price'] = (float) $uvpPrice;
        $transport->setData('document', $document);
    }
}
```

The product collection selects all attributes, so `uvp_price` is already loaded.

The frontend extension of the previous section (`uvpPriceText` on `tile`) adds the value to the tile. In the theme's tile template:

```html
<span x-show="uvpPriceText" class="text-gray-500 line-through" x-text="uvpPriceText"></span>
```

Run `bin/magento typesense:reindex --entity=product` so the collection is created with the new field. Without Zero-Downtime Reindex a full reindex reuses the existing collection, so delete the product collections first (`bin/magento typesense:collection:delete --entity=product --force`). Optionally add `uvp_price` as a facet (declare the field with `'facet' => true`), a sort option (code `uvp_price`) and a header search field with the DI arguments above.

## Custom entity indexers

Implement [`EntityIndexerInterface`](../Api/EntityIndexerInterface.php) in your own module. This example indexes one sample post. Replace the sample with a store-filtered query that loads records in batches.

```php
<?php

declare(strict_types=1);

namespace Vendor\Module\Model\Indexer;

use RunAsRoot\TypeSense\Api\EntityIndexerInterface;

class BlogPostEntityIndexer implements EntityIndexerInterface
{
    public function getEntityType(): string
    {
        return 'blog_post';
    }

    public function getIndexerCode(): string
    {
        return 'vendor_module_blog_post';
    }

    public function getSchemaFields(): array
    {
        return [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'content', 'type' => 'string'],
        ];
    }

    public function getDocumentId(int $entityId): string
    {
        return (string) $entityId;
    }

    public function buildDocuments(array $entityIds, int $storeId): iterable
    {
        if ($entityIds === [] || in_array(1, $entityIds, true)) {
            yield [
                'id' => $this->getDocumentId(1),
                'title' => 'Daypack size guide',
                'content' => 'How to choose the right capacity for a day trip.',
            ];
        }
    }
}
```

An empty `$entityIds` array requests a full build. For a partial update, yield only the requested records that still belong in that store. The orchestrator uses `getDocumentId()` to delete requested IDs missing from the result. Its return value must match the string `id` in each document.

Register the indexer under the same entity type in your module’s `etc/di.xml`.

```xml
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="urn:magento:framework:ObjectManager/etc/config.xsd">
    <type name="RunAsRoot\TypeSense\Model\Indexer\EntityIndexerPool">
        <arguments>
            <argument name="indexers" xsi:type="array">
                <item name="blog_post" xsi:type="object">Vendor\Module\Model\Indexer\BlogPostEntityIndexer</item>
            </argument>
        </arguments>
    </type>
</config>
```

After deploying the new module, refresh DI and clean the configuration cache. Run `bin/magento typesense:reindex --entity=blog_post` to build the collection. Pool registration makes the entity available to the Typesense CLI. If you also want a Magento indexer or automatic change tracking, register those in your module. Explicitly decide which fields and collections a storefront may search before expanding a public key.
