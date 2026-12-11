<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\Decompound\NameDecompounder;
use RunAsRoot\TypeSense\Model\Search\SearchableAttributesProvider;

class ProductSchemaProvider implements ProductSchemaProviderInterface
{
    public const string EVENT_SCHEMA_FIELDS = 'run_as_root_typesense_product_schema_fields';

    // Typesense stems the indexed tokens, so filter_by on a stemmed field also matches variants
    // (type_id:=simples finds "simple"). Identifiers and facet values (sku, additional attributes,
    // category paths) must stay exact for facets, virtual categories and boosting rules.
    private const array UNSTEMMED_SEARCHABLE_FIELDS = ['sku'];

    // Every field getFields() can declare, including the feature-dependent ones, so an additional
    // attribute of the same name never duplicates or overwrites a core field.
    public const array RESERVED_FIELDS = [
        'id', 'product_id', 'name', 'sku', 'url', 'image_url', 'price', 'final_price', 'regular_price',
        'description', 'short_description', 'categories', 'category_ids', 'categories.lvl0', 'categories.lvl1',
        'categories.lvl2', 'in_stock', 'is_new', 'type_id', 'visibility', 'created_at', 'updated_at',
        'sales_count', 'recommended_score', 'rating_summary', 'review_count', 'children', 'children_text', 'crosssell_ids',
        'categories_text',
        NameDecompounder::FIELD, 'embedding',
    ];

    public function __construct(
        private readonly TypeSenseConfigInterface $config,
        private readonly SortableAttributeProvider $sortableAttributes,
        private readonly ManagerInterface $eventManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function getCollectionSettings(): array
    {
        return ['enable_nested_fields' => true];
    }

    /** @return array<int, array<string, mixed>> */
    public function getFields(): array
    {
        $infixFields = $this->config->isInfixEnabled() ? $this->config->getInfixFields() : [];
        $stemFields = $this->config->isStemEnabled()
            ? [
                ...array_diff(array_keys(SearchableAttributesProvider::CORE_FIELDS), self::UNSTEMMED_SEARCHABLE_FIELDS),
                ...$this->config->getStemFields(),
            ]
            : [];

        $fields = [
            ['name' => 'id', 'type' => 'string'],
            ['name' => 'product_id', 'type' => 'int32'],
            // String fields can only be sorted on when declared sortable (the "Name" sort options).
            ['name' => 'name', 'type' => 'string', 'sort' => true],
            ['name' => 'sku', 'type' => 'string'],
            ['name' => 'url', 'type' => 'string'],
            ['name' => 'image_url', 'type' => 'string'],
            // Faceted for the listing price slider's min/max stats.
            ['name' => 'price', 'type' => 'float', 'facet' => true],
            ['name' => 'final_price', 'type' => 'float'],
            ['name' => 'regular_price', 'type' => 'float'],
            ['name' => 'description', 'type' => 'string', 'optional' => true],
            ['name' => 'short_description', 'type' => 'string', 'optional' => true],
            ['name' => 'categories', 'type' => 'string[]'],
            ['name' => 'category_ids', 'type' => 'int32[]', 'facet' => true],
            ['name' => 'categories.lvl0', 'type' => 'string[]', 'facet' => true],
            ['name' => 'categories.lvl1', 'type' => 'string[]', 'facet' => true],
            ['name' => 'categories.lvl2', 'type' => 'string[]', 'facet' => true],
            // Typesense sorts bools by default; explicit because listings rely on in_stock:desc (out of stock last).
            ['name' => 'in_stock', 'type' => 'bool', 'facet' => true, 'sort' => true],
            ['name' => 'is_new', 'type' => 'bool', 'facet' => true, 'optional' => true],
            ['name' => 'type_id', 'type' => 'string', 'facet' => true],
            ['name' => 'visibility', 'type' => 'int32'],
            ['name' => 'created_at', 'type' => 'int64'],
            ['name' => 'updated_at', 'type' => 'int64'],
            ['name' => 'sales_count', 'type' => 'int32'],
            ['name' => 'recommended_score', 'type' => 'int32', 'optional' => true],
            ['name' => 'rating_summary', 'type' => 'int32'],
            ['name' => 'review_count', 'type' => 'int32'],
            // Display-only listing data for grouped products; the parent's attribute fields and children_text
            // carry the children's values for filtering and search.
            ['name' => 'children', 'type' => 'object[]', 'optional' => true, 'index' => false],
            ['name' => 'children_text', 'type' => 'string[]', 'optional' => true],
            // Read by the header search for the top hit's cross-sells.
            ['name' => 'crosssell_ids', 'type' => 'int32[]', 'optional' => true],
        ];

        $sortableAttributes = $this->sortableAttributes->getSortableAttributes();

        // Config imported from files bypasses the admin source that hides core attributes, and Typesense
        // rejects a schema with duplicate field names. Sort attributes are indexed like additional ones.
        $indexedAttributes = array_unique([...$this->config->getAdditionalAttributes(), ...array_keys($sortableAttributes)]);
        $additionalAttributes = array_diff($indexedAttributes, self::RESERVED_FIELDS);
        foreach ($additionalAttributes as $attrCode) {
            // An array even for a single select: a composite parent holds the values of all its children.
            $fields[] = ['name' => $attrCode, 'type' => 'string[]', 'optional' => true, 'facet' => true];
        }

        foreach ($sortableAttributes as $attrCode => $type) {
            $fields[] = [
                'name' => SortableAttributeProvider::getFieldName($attrCode),
                'type' => $type,
                'optional' => true,
                'sort' => true,
            ];
        }

        // Text representation of categories for embedding
        $fields[] = ['name' => 'categories_text', 'type' => 'string', 'optional' => true];

        if ($this->config->isGermanDecompoundingEnabled()) {
            $fields[] = ['name' => NameDecompounder::FIELD, 'type' => 'string', 'optional' => true];
        }

        // Extension fields get the same infix and stem flags, as the admin offers them as infix fields too.
        $fields = array_map(
            fn(array $field): array => $this->applyTextFlags($field, $infixFields, $stemFields),
            $this->appendExtensionFields($fields),
        );

        // Auto-embedding for conversational and hybrid search
        if ($this->config->isConversationalSearchEnabled() || $this->config->isHybridSearchEnabled()) {
            $fields = $this->appendEmbeddingField($fields);
        }

        return $fields;
    }

    /**
     * Typesense rejects a schema whose embedding is generated from a missing or non-text field, which fails the
     * whole reindex; such fields (e.g. "Name (decompounded)" while decompounding is off) are left out.
     *
     * @param array<int, array<string, mixed>> $fields
     * @return array<int, array<string, mixed>>
     */
    private function appendEmbeddingField(array $fields): array
    {
        $configuredFields = $this->config->getEmbeddingFields();
        $sourceFields = array_values(array_intersect($configuredFields, $this->getTextFieldNames($fields)));
        $ignoredFields = implode(', ', array_diff($configuredFields, $sourceFields));

        if ($sourceFields === []) {
            $this->logger->warning(sprintf(
                'Typesense product schema has no embedding field: no embedding source field is a text field of the schema%s.',
                $ignoredFields === '' ? '' : ' (ignored: ' . $ignoredFields . ')',
            ));

            return $fields;
        }

        if ($ignoredFields !== '') {
            $this->logger->warning(sprintf(
                'Typesense embedding source fields %s are not text fields of the product schema and were ignored.',
                $ignoredFields,
            ));
        }

        $fields[] = [
            'name' => 'embedding',
            'type' => 'float[]',
            'embed' => [
                'from' => $sourceFields,
                'model_config' => [
                    'model_name' => $this->config->getEmbeddingModel(),
                ],
            ],
        ];

        return $fields;
    }

    /**
     * @param array<int, array<string, mixed>> $fields
     * @return string[]
     */
    private function getTextFieldNames(array $fields): array
    {
        $names = [];
        foreach ($fields as $field) {
            if (in_array($field['type'] ?? null, ['string', 'string[]'], true)) {
                $names[] = $field['name'];
            }
        }

        return $names;
    }

    /**
     * @param array<int, array<string, mixed>> $fields
     * @return array<int, array<string, mixed>>
     */
    private function appendExtensionFields(array $fields): array
    {
        $transport = new DataObject(['fields' => []]);
        $this->eventManager->dispatch(self::EVENT_SCHEMA_FIELDS, ['transport' => $transport]);

        $extensionFields = $transport->getData('fields');
        if (!is_array($extensionFields)) {
            $this->logger->warning(sprintf(
                'Typesense schema fields set by an observer must be an array, got %s; they were ignored.',
                get_debug_type($extensionFields),
            ));

            return $fields;
        }

        $knownNames = array_column($fields, 'name');
        foreach ($extensionFields as $extensionField) {
            $name = is_array($extensionField) ? ($extensionField['name'] ?? null) : null;
            if (!is_string($name) || $name === '') {
                $this->logger->warning(
                    'Typesense schema field added by an observer has no non-empty string "name" and was ignored.',
                );
                continue;
            }

            if (in_array($name, $knownNames, true)) {
                $this->logger->warning(sprintf(
                    'Typesense schema field "%s" added by an observer already exists and was ignored.',
                    $name,
                ));
                continue;
            }

            $fields[] = $extensionField;
            $knownNames[] = $name;
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $field
     * @param string[] $infixFields
     * @param string[] $stemFields
     * @return array<string, mixed>
     */
    private function applyTextFlags(array $field, array $infixFields, array $stemFields): array
    {
        if (!in_array($field['type'] ?? null, ['string', 'string[]'], true)) {
            return $field;
        }

        if (in_array($field['name'], $stemFields, true)) {
            $field['stem'] = true;
        }

        if (in_array($field['name'], $infixFields, true)) {
            $field['infix'] = true;
        }

        return $field;
    }
}
