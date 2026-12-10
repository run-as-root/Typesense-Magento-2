# Extending TypeSense

This module has extension points for adding fields to the product document and the schema, for exposing them in search, facets and sorting, and for adding behaviour to the storefront components. None of them needs a class rewrite or a plugin.

- [PHP events](#php-events)
- [DI arguments](#di-arguments)
- [Frontend component extensions](#frontend-component-extensions)
- [Window events](#window-events)
- [Example: a `uvp_price` field](#example-a-uvp_price-field)

## PHP events

All events are dispatched through Magento's event manager, so register observers in your module's `etc/events.xml`. The event names are constants on `ProductDataBuilder` and `ProductSchemaProvider`.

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

### `run_as_root_typesense_product_schema_fields`

`ProductSchemaProvider::EVENT_SCHEMA_FIELDS`. Dispatched when the product schema is built.

| Key         | Type                           | Description                                              |
|-------------|--------------------------------|----------------------------------------------------------|
| `transport` | `Magento\Framework\DataObject` | `fields` holds a list of Typesense field definitions.    |

`fields` starts empty. Append field definitions as Typesense expects them (`['name' => 'uvp_price', 'type' => 'float', 'optional' => true]`). A field whose `name` already exists in the schema, or was added by an earlier observer, is dropped and a warning is logged. Change the schema, then reindex: a new field only exists in collections built after it was added.

### `run_as_root_typesense_product_category_data`

`ProductDataBuilder::EVENT_CATEGORY_DATA`. Dispatched per product before the category data is put into the document.

| Key         | Type                            | Description                                          |
|-------------|---------------------------------|------------------------------------------------------|
| `product`   | `Magento\Catalog\Model\Product` | The product the document is built for.               |
| `store_id`  | `int`                           | The store the document is built for.                 |
| `transport` | `Magento\Framework\DataObject`  | `category_data` holds the resolved category data.    |

An observer may change `category_data`, for example to add or remove categories a product is shown in.

### `run_as_root_typesense_product_collection_load_before`

`ProductDataBuilder::EVENT_COLLECTION_LOAD_BEFORE`. Dispatched once per batch, after the product collection is configured and before it is loaded.

| Key          | Type                                                              | Description                                                 |
|--------------|-------------------------------------------------------------------|-------------------------------------------------------------|
| `collection` | `Magento\Catalog\Model\ResourceModel\Product\Collection`          | The collection about to be loaded.                          |
| `store_id`   | `int`                                                             | The store the batch is built for.                           |
| `entity_ids` | `int[]`                                                           | The product ids of a partial reindex; empty for a full one. |

An observer may modify the collection, for example `addAttributeToSelect()`, so that a document observer finds its attribute already loaded instead of triggering one query per product.

## DI arguments

Three classes take their extra values as constructor arguments. Set them in `di.xml`.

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

`SortOptionPool` takes `extraOptions` (option key => option). Each option needs `label`, `value` (the Typesense `sort_by` expression) and `code`. An extra option cannot replace one of the fixed options. The key shows up in the "Sort Options" setting.

```xml
<type name="RunAsRoot\TypeSense\Model\Listing\SortOptionPool">
    <arguments>
        <argument name="extraOptions" xsi:type="array">
            <item name="uvp_price_asc" xsi:type="array">
                <item name="label" xsi:type="string">UVP Price: Low to High</item>
                <item name="value" xsi:type="string">uvp_price:asc</item>
                <item name="code" xsi:type="string">uvp_price_asc</item>
            </item>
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

Initialisation happens on `alpine:init`. Register your entry before that: an inline script rendered in the page (it runs before Alpine starts) is early enough, a script loaded later is not. Queue by creating the array if it does not exist yet:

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

Dispatched on a click on a suggestion row, product card or chip of the header search. The detail is `{type, term, name, url, index, item?, document?}`. `document` is the Typesense document of the clicked product, and is only present for product rows (like `item`).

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

Make sure the product collection loads the attribute. In the same module, an observer on `run_as_root_typesense_product_collection_load_before` can call `$observer->getData('collection')->addAttributeToSelect('uvp_price')`.

The frontend extension of the previous section (`uvpPriceText` on `tile`) adds the value to the tile. In the theme's tile template:

```html
<span x-show="uvpPriceText" class="text-gray-500 line-through" x-text="uvpPriceText"></span>
```

Run `bin/magento typesense:reindex --entity=product` so the collection is created with the new field, and optionally add `uvp_price` as a facet and `uvp_price_asc` as a sort option with the DI arguments above.
