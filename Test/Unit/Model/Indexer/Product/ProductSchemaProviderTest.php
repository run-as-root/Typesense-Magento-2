<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use Magento\Framework\Event\ManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductSchemaProvider;
use RunAsRoot\TypeSense\Model\Indexer\Product\SortableAttributeProvider;
use RunAsRoot\TypeSense\Model\Listing\SortOptionProvider;

final class ProductSchemaProviderTest extends TestCase
{
    private TypeSenseConfigInterface&MockObject $config;
    private SortableAttributeProvider&MockObject $sortableAttributes;
    private ManagerInterface&MockObject $eventManager;
    private LoggerInterface&MockObject $logger;
    private ProductSchemaProvider $sut;

    protected function setUp(): void
    {
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('getAdditionalAttributes')->willReturn([]);

        $this->sortableAttributes = $this->createMock(SortableAttributeProvider::class);

        $this->eventManager = $this->createMock(ManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->sut = new ProductSchemaProvider(
            $this->config,
            $this->sortableAttributes,
            $this->eventManager,
            $this->logger,
        );
    }

    public function test_extension_fields_are_appended(): void
    {
        $this->stubObserverFields([['name' => 'uvp_price', 'type' => 'float', 'optional' => true]]);

        $fields = $this->sut->getFields();

        self::assertCount(1, array_keys(array_column($fields, 'name'), 'uvp_price', true));
        self::assertSame(
            ['name' => 'uvp_price', 'type' => 'float', 'optional' => true],
            $fields[array_key_last($fields)],
        );
    }

    public function test_extension_field_duplicating_core_field_is_dropped_and_logged(): void
    {
        $this->stubObserverFields([['name' => 'price', 'type' => 'string']]);
        $this->logger->expects(self::once())->method('warning')->with(self::stringContains('price'));

        $fields = $this->sut->getFields();

        $priceFields = array_filter($fields, static fn (array $field): bool => $field['name'] === 'price');
        self::assertCount(1, $priceFields);
        self::assertSame('float', $this->findField($fields, 'price')['type']);
    }

    public function test_extension_field_added_twice_keeps_first_and_warns_once(): void
    {
        $this->stubObserverFields([
            ['name' => 'uvp_price', 'type' => 'float'],
            ['name' => 'uvp_price', 'type' => 'string'],
        ]);
        $this->logger->expects(self::once())->method('warning')->with(self::stringContains('uvp_price'));

        $fields = $this->sut->getFields();

        self::assertCount(1, array_keys(array_column($fields, 'name'), 'uvp_price', true));
        self::assertSame('float', $this->findField($fields, 'uvp_price')['type']);
    }

    public function test_invalid_extension_fields_are_skipped_and_logged(): void
    {
        $this->stubObserverFields([
            'not an array',
            ['type' => 'float'],
            ['name' => '', 'type' => 'float'],
            ['name' => 42, 'type' => 'float'],
            ['name' => 'uvp_price', 'type' => 'float'],
        ]);
        $this->logger->expects(self::exactly(4))->method('warning');

        $fields = $this->sut->getFields();

        self::assertSame(['name' => 'uvp_price', 'type' => 'float'], $fields[array_key_last($fields)]);
    }

    public function test_non_array_extension_fields_are_ignored_and_logged(): void
    {
        $this->eventManager->method('dispatch')->willReturnCallback(
            static function (string $eventName, array $data): void {
                $data['transport']->setData('fields', 'uvp_price');
            },
        );
        $this->logger->expects(self::once())->method('warning')->with(self::stringContains('string'));

        $fields = $this->sut->getFields();

        self::assertSame('categories_text', $fields[array_key_last($fields)]['name']);
    }

    /** @param list<mixed> $extensionFields */
    private function stubObserverFields(array $extensionFields): void
    {
        $this->eventManager->method('dispatch')->willReturnCallback(
            static function (string $eventName, array $data) use ($extensionFields): void {
                $data['transport']->setData('fields', [...$data['transport']->getData('fields'), ...$extensionFields]);
            },
        );
    }

    public function test_get_fields_returns_array(): void
    {
        $fields = $this->sut->getFields();

        self::assertIsArray($fields);
        self::assertNotEmpty($fields);
    }

    public function test_get_fields_contains_id_field(): void
    {
        $fields = $this->sut->getFields();
        $fieldNames = array_column($fields, 'name');

        self::assertContains('id', $fieldNames);

        $idField = $this->findField($fields, 'id');
        self::assertSame('string', $idField['type']);
    }

    public function test_get_fields_contains_product_id_as_int32(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'product_id');
        self::assertSame('int32', $field['type']);
    }

    public function test_get_fields_contains_name_as_string(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'name');
        self::assertSame('string', $field['type']);
    }

    public function test_get_fields_contains_sku_as_string(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'sku');
        self::assertSame('string', $field['type']);
    }

    public function test_get_fields_contains_price_as_float(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'price');
        self::assertSame('float', $field['type']);
    }

    public function test_get_fields_contains_final_and_regular_price_as_float_without_special_price(): void
    {
        $fields = $this->sut->getFields();

        self::assertSame('float', $this->findField($fields, 'final_price')['type']);
        self::assertSame('float', $this->findField($fields, 'regular_price')['type']);
        self::assertNotContains('special_price', array_column($fields, 'name'));
    }

    public function test_schema_enables_nested_fields_and_declares_children_unindexed(): void
    {
        $field = $this->findField($this->sut->getFields(), 'children');

        self::assertSame(['enable_nested_fields' => true], $this->sut->getCollectionSettings());
        self::assertSame('object[]', $field['type']);
        self::assertTrue($field['optional']);
        self::assertFalse($field['index']);
    }

    public function test_get_fields_contains_categories_as_string_array(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'categories');
        self::assertSame('string[]', $field['type']);
    }

    public function test_get_fields_contains_category_ids_as_faceted_int32_array(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'category_ids');
        self::assertSame('int32[]', $field['type']);
        self::assertTrue($field['facet'] ?? false, 'The category facet counts category_ids');
    }

    public function test_get_fields_contains_hierarchical_category_facets(): void
    {
        $fields = $this->sut->getFields();
        $fieldNames = array_column($fields, 'name');

        self::assertContains('categories.lvl0', $fieldNames);
        self::assertContains('categories.lvl1', $fieldNames);
        self::assertContains('categories.lvl2', $fieldNames);

        foreach (['categories.lvl0', 'categories.lvl1', 'categories.lvl2'] as $facetName) {
            $field = $this->findField($fields, $facetName);
            self::assertSame('string[]', $field['type']);
            self::assertTrue($field['facet'], "Field {$facetName} should be a facet");
        }
    }

    public function test_get_fields_contains_in_stock_as_bool_facet(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'in_stock');
        self::assertSame('bool', $field['type']);
        self::assertTrue($field['facet']);
    }

    public function test_is_new_is_an_optional_bool_facet_for_the_new_badge(): void
    {
        $field = $this->findField($this->sut->getFields(), 'is_new');

        self::assertSame('bool', $field['type']);
        self::assertTrue($field['facet'] ?? false);
        self::assertTrue($field['optional'] ?? false);
    }

    public function test_price_is_a_float_facet_for_the_price_slider_stats(): void
    {
        $field = $this->findField($this->sut->getFields(), 'price');

        self::assertSame('float', $field['type']);
        self::assertTrue($field['facet'] ?? false);
    }

    public function test_in_stock_is_sortable_for_out_of_stock_last_listings(): void
    {
        $field = $this->findField($this->sut->getFields(), 'in_stock');

        self::assertTrue($field['sort'] ?? false);
    }

    public function test_name_is_sortable_for_the_name_sort_options(): void
    {
        $field = $this->findField($this->sut->getFields(), 'name');

        self::assertTrue($field['sort'] ?? false);
    }

    public function test_every_offered_sort_option_sorts_by_a_sortable_field(): void
    {
        $fields = $this->sut->getFields();

        foreach (SortOptionProvider::STATIC_OPTIONS as $option) {
            $clauses = $option['value'] === '' ? [] : explode(',', $option['value']);
            foreach ($clauses as $clause) {
                $field = $this->findField($fields, explode(':', $clause)[0]);
                $numeric = in_array($field['type'], ['int32', 'int64', 'float', 'bool'], true);
                self::assertTrue($numeric || ($field['sort'] ?? false), "{$field['name']} is not sortable");
            }
        }
    }

    public function test_sortable_attributes_get_an_optional_sortable_companion_field(): void
    {
        $this->sortableAttributes->method('getSortableAttributes')->willReturn([
            'volume_percent' => 'float',
            'trade_name' => 'string',
        ]);
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('getAdditionalAttributes')->willReturn(['volume_percent']);
        $sut = new ProductSchemaProvider($this->config, $this->sortableAttributes, $this->eventManager, $this->logger);

        $fields = $sut->getFields();

        self::assertSame(
            ['name' => 'volume_percent_sort', 'type' => 'float', 'optional' => true, 'sort' => true],
            $this->findField($fields, 'volume_percent_sort'),
        );
        self::assertSame(
            ['name' => 'trade_name_sort', 'type' => 'string', 'optional' => true, 'sort' => true],
            $this->findField($fields, 'trade_name_sort'),
        );
        self::assertSame('string[]', $this->findField($fields, 'trade_name')['type']);
        self::assertCount(1, array_keys(array_column($fields, 'name'), 'volume_percent'));
    }

    public function test_get_fields_contains_type_id_as_string_facet(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'type_id');
        self::assertSame('string', $field['type']);
        self::assertTrue($field['facet']);
    }

    public function test_get_fields_contains_visibility_as_int32(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'visibility');
        self::assertSame('int32', $field['type']);
    }

    public function test_get_fields_contains_created_at_as_int64(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'created_at');
        self::assertSame('int64', $field['type']);
    }

    public function test_get_fields_contains_updated_at_as_int64(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'updated_at');
        self::assertSame('int64', $field['type']);
    }

    public function test_get_fields_contains_description_as_optional_string(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'description');
        self::assertSame('string', $field['type']);
        self::assertTrue($field['optional']);
    }

    public function test_get_fields_contains_short_description_as_optional_string(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'short_description');
        self::assertSame('string', $field['type']);
        self::assertTrue($field['optional']);
    }

    public function test_get_fields_contains_url_as_string(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'url');
        self::assertSame('string', $field['type']);
    }

    public function test_get_fields_contains_image_url_as_string(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'image_url');
        self::assertSame('string', $field['type']);
    }

    public function test_get_fields_contains_sales_count_as_int32(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'sales_count');
        self::assertSame('int32', $field['type']);
    }

    public function test_recommended_score_is_an_optional_int32(): void
    {
        $field = $this->findField($this->sut->getFields(), 'recommended_score');

        self::assertSame('int32', $field['type']);
        self::assertTrue($field['optional']);
    }

    public function test_cross_sell_ids_are_an_optional_int32_array(): void
    {
        $field = $this->findField($this->sut->getFields(), 'crosssell_ids');

        self::assertSame('int32[]', $field['type']);
        self::assertTrue($field['optional']);
        self::assertContains('crosssell_ids', ProductSchemaProvider::RESERVED_FIELDS);
    }

    public function test_get_fields_contains_rating_summary_as_int32(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'rating_summary');
        self::assertSame('int32', $field['type']);
    }

    public function test_get_fields_contains_review_count_as_int32(): void
    {
        $fields = $this->sut->getFields();

        $field = $this->findField($fields, 'review_count');
        self::assertSame('int32', $field['type']);
    }

    public function test_get_fields_includes_additional_attributes_as_optional_facet_string_arrays(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(['color', 'size']);

        $sut = new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger);
        $fields = $sut->getFields();

        // Composite parents hold their children's values too, so even a single select can have several.
        $colorField = $this->findField($fields, 'color');
        self::assertSame('string[]', $colorField['type']);
        self::assertTrue($colorField['optional']);
        self::assertTrue($colorField['facet']);

        $sizeField = $this->findField($fields, 'size');
        self::assertSame('string[]', $sizeField['type']);
        self::assertTrue($sizeField['optional']);
        self::assertTrue($sizeField['facet']);
    }

    public function test_additional_attributes_named_like_core_fields_do_not_duplicate_them(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(['short_description', 'color', 'price']);

        $sut = new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger);
        $fields = $sut->getFields();
        $fieldNames = array_column($fields, 'name');

        self::assertSame($fieldNames, array_values(array_unique($fieldNames)));
        self::assertSame('string', $this->findField($fields, 'short_description')['type']);
        self::assertSame('float', $this->findField($fields, 'price')['type']);
        self::assertContains('color', $fieldNames);
    }

    public function test_additional_attributes_named_like_late_core_fields_do_not_duplicate_them(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(
            ['categories_text', 'name_decompounded', 'embedding', 'is_new', 'category_ids', 'children', 'children_text', 'color'],
        );
        $config->method('isGermanDecompoundingEnabled')->willReturn(true);
        $config->method('isConversationalSearchEnabled')->willReturn(true);
        $config->method('getEmbeddingFields')->willReturn(['name']);

        $fields = (new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger))->getFields();
        $fieldNames = array_column($fields, 'name');

        self::assertSame($fieldNames, array_values(array_unique($fieldNames)));
        self::assertSame('bool', $this->findField($fields, 'is_new')['type']);
        self::assertContains('color', $fieldNames);
    }

    public function test_reserved_fields_cover_every_core_field_with_all_features_enabled(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $config->method('isGermanDecompoundingEnabled')->willReturn(true);
        $config->method('isConversationalSearchEnabled')->willReturn(true);
        $config->method('getEmbeddingFields')->willReturn(['name']);

        $fieldNames = array_column((new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger))->getFields(), 'name');

        self::assertEqualsCanonicalizing($fieldNames, ProductSchemaProvider::RESERVED_FIELDS);
    }

    public function test_get_fields_returns_no_additional_attribute_fields_when_none_configured(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);

        $sut = new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger);
        $fieldNames = array_column($sut->getFields(), 'name');

        $coreNames = ['id', 'product_id', 'name', 'sku', 'url', 'image_url', 'price',
            'final_price', 'regular_price', 'description', 'short_description', 'categories', 'category_ids',
            'categories.lvl0', 'categories.lvl1', 'categories.lvl2', 'in_stock', 'is_new', 'type_id',
            'visibility', 'created_at', 'updated_at', 'sales_count', 'recommended_score', 'rating_summary',
            'review_count', 'children', 'children_text', 'crosssell_ids', 'categories_text'];

        self::assertSame($coreNames, $fieldNames);
    }

    public function test_get_fields_includes_embedding_when_conversational_enabled(): void
    {
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('isConversationalSearchEnabled')->willReturn(true);
        $this->config->method('getEmbeddingFields')->willReturn(['name', 'description']);
        $this->config->method('getAdditionalAttributes')->willReturn([]);

        $sut = new ProductSchemaProvider($this->config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger);
        $fields = $sut->getFields();
        $fieldNames = array_column($fields, 'name');

        self::assertContains('embedding', $fieldNames);

        $embeddingField = array_values(array_filter($fields, fn($f) => $f['name'] === 'embedding'))[0];
        self::assertSame('float[]', $embeddingField['type']);
        self::assertSame(['name', 'description'], $embeddingField['embed']['from']);
    }

    public function test_get_fields_excludes_embedding_when_conversational_disabled(): void
    {
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('isConversationalSearchEnabled')->willReturn(false);
        $this->config->method('getAdditionalAttributes')->willReturn([]);

        $sut = new ProductSchemaProvider($this->config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger);
        $fields = $sut->getFields();
        $fieldNames = array_column($fields, 'name');

        self::assertNotContains('embedding', $fieldNames);
    }

    public function test_embedding_field_uses_the_configured_model_and_fields(): void
    {
        $this->config->method('isConversationalSearchEnabled')->willReturn(true);
        $this->config->method('getEmbeddingFields')->willReturn(['name', 'categories_text']);
        $this->config->method('getEmbeddingModel')->willReturn('ts/multilingual-e5-small');

        self::assertSame(
            [
                'name' => 'embedding',
                'type' => 'float[]',
                'embed' => [
                    'from' => ['name', 'categories_text'],
                    'model_config' => ['model_name' => 'ts/multilingual-e5-small'],
                ],
            ],
            $this->findField($this->sut->getFields(), 'embedding'),
        );
    }

    public function test_embedding_field_exists_when_only_hybrid_is_on(): void
    {
        $this->config->method('isConversationalSearchEnabled')->willReturn(false);
        $this->config->method('isHybridSearchEnabled')->willReturn(true);
        $this->config->method('getEmbeddingFields')->willReturn(['name']);
        $this->config->method('getEmbeddingModel')->willReturn('ts/all-MiniLM-L12-v2');

        self::assertContains('embedding', array_column($this->sut->getFields(), 'name'));
    }

    public function test_no_embedding_field_without_embedding_source_fields(): void
    {
        $this->config->method('isHybridSearchEnabled')->willReturn(true);
        $this->config->method('getEmbeddingFields')->willReturn([]);
        $this->logger->expects(self::once())->method('warning')->with(self::stringContains('embedding'));

        self::assertNotContains('embedding', array_column($this->sut->getFields(), 'name'));
    }

    public function test_embedding_source_field_missing_from_the_schema_is_dropped_and_logged(): void
    {
        $this->config->method('isHybridSearchEnabled')->willReturn(true);
        $this->config->method('isGermanDecompoundingEnabled')->willReturn(false);
        $this->config->method('getEmbeddingFields')->willReturn(['name', 'name_decompounded', 'price']);
        $this->logger->expects(self::once())->method('warning')
            ->with(self::logicalAnd(self::stringContains('name_decompounded'), self::stringContains('price')));

        self::assertSame(['name'], $this->findField($this->sut->getFields(), 'embedding')['embed']['from']);
    }

    public function test_extension_field_can_be_an_embedding_source_field(): void
    {
        $this->stubObserverFields([['name' => 'deepest_category', 'type' => 'string', 'optional' => true]]);
        $this->config->method('isHybridSearchEnabled')->willReturn(true);
        $this->config->method('getEmbeddingFields')->willReturn(['deepest_category', 'name']);
        $this->logger->expects(self::never())->method('warning');

        self::assertSame(
            ['deepest_category', 'name'],
            $this->findField($this->sut->getFields(), 'embedding')['embed']['from'],
        );
    }

    public function test_no_embedding_field_when_every_source_field_is_missing(): void
    {
        $this->config->method('isHybridSearchEnabled')->willReturn(true);
        $this->config->method('getEmbeddingFields')->willReturn(['name_decompounded', 'unknown']);
        $this->logger->expects(self::once())->method('warning')->with(self::stringContains('name_decompounded'));

        self::assertNotContains('embedding', array_column($this->sut->getFields(), 'name'));
    }

    public function test_only_full_text_searchable_fields_get_stem_flag_when_enabled(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(['color']);
        $config->method('isStemEnabled')->willReturn(true);
        $config->method('isGermanDecompoundingEnabled')->willReturn(true);
        $fields = (new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger))->getFields();

        $stemmed = ['name', 'description', 'short_description', 'categories_text', 'name_decompounded', 'children_text'];
        foreach ($stemmed as $name) {
            self::assertTrue($this->findField($fields, $name)['stem'] ?? false, "{$name} should stem");
        }

        $exact = ['id', 'sku', 'url', 'image_url', 'type_id', 'categories', 'categories.lvl0', 'categories.lvl1',
            'categories.lvl2', 'color', 'price', 'product_id', 'category_ids', 'in_stock'];
        foreach ($exact as $name) {
            self::assertArrayNotHasKey('stem', $this->findField($fields, $name), "{$name} should not stem");
        }
    }

    public function test_stem_flag_absent_when_disabled(): void
    {
        $fields = $this->sut->getFields();

        self::assertArrayNotHasKey('stem', $this->findField($fields, 'name'));
    }

    public function test_configured_stem_fields_are_stemmed(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(['color_group', 'material']);
        $config->method('isStemEnabled')->willReturn(true);
        $config->method('getStemFields')->willReturn(['material']);
        $fields = (new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger))->getFields();

        self::assertTrue($this->findField($fields, 'material')['stem']);
        self::assertArrayNotHasKey('stem', $this->findField($fields, 'color_group'));
    }

    public function test_stem_fields_are_ignored_when_stemming_is_off(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(['color_group', 'material']);
        $config->method('isStemEnabled')->willReturn(false);
        $config->method('getStemFields')->willReturn(['material']);
        $fields = (new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger))->getFields();

        self::assertArrayNotHasKey('stem', $this->findField($fields, 'material'));
    }

    public function test_sku_can_opt_into_stemming(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $config->method('isStemEnabled')->willReturn(true);
        $config->method('getStemFields')->willReturn(['sku']);
        $fields = (new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger))->getFields();

        self::assertTrue($this->findField($fields, 'sku')['stem']);
    }

    public function test_infix_flag_only_on_configured_fields(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $config->method('isInfixEnabled')->willReturn(true);
        $config->method('getInfixFields')->willReturn(['name', 'price']);
        $fields = (new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger))->getFields();

        self::assertTrue($this->findField($fields, 'name')['infix']);
        self::assertArrayNotHasKey('infix', $this->findField($fields, 'sku'));
        self::assertArrayNotHasKey('infix', $this->findField($fields, 'price'));
    }

    public function test_extension_fields_get_infix_and_stem_flags_like_core_fields(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $config->method('isInfixEnabled')->willReturn(true);
        $config->method('getInfixFields')->willReturn(['uvp_label']);
        $config->method('isStemEnabled')->willReturn(true);
        $this->stubObserverFields([
            ['name' => 'uvp_label', 'type' => 'string', 'optional' => true],
            ['name' => 'uvp_price', 'optional' => true],
        ]);
        $fields = (new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger))->getFields();

        self::assertTrue($this->findField($fields, 'uvp_label')['infix']);
        self::assertArrayNotHasKey('infix', $this->findField($fields, 'uvp_price'));
    }

    public function test_infix_flag_absent_when_disabled(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $config->method('isInfixEnabled')->willReturn(false);
        $config->method('getInfixFields')->willReturn(['name']);
        $fields = (new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger))->getFields();

        self::assertArrayNotHasKey('infix', $this->findField($fields, 'name'));
    }

    public function test_schema_has_name_decompounded_only_when_enabled(): void
    {
        self::assertNotContains('name_decompounded', array_column($this->sut->getFields(), 'name'));

        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $config->method('isGermanDecompoundingEnabled')->willReturn(true);
        $fields = (new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger))->getFields();

        self::assertSame(
            ['name' => 'name_decompounded', 'type' => 'string', 'optional' => true],
            $this->findField($fields, 'name_decompounded'),
        );
    }

    public function test_name_decompounded_gets_stem_and_infix_flags(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $config->method('isGermanDecompoundingEnabled')->willReturn(true);
        $config->method('isStemEnabled')->willReturn(true);
        $config->method('isInfixEnabled')->willReturn(true);
        $config->method('getInfixFields')->willReturn(['name_decompounded']);

        $field = $this->findField((new ProductSchemaProvider($config, $this->createMock(SortableAttributeProvider::class), $this->eventManager, $this->logger))->getFields(), 'name_decompounded');

        self::assertTrue($field['stem']);
        self::assertTrue($field['infix']);
    }

    public function test_children_text_is_an_optional_searchable_string_array(): void
    {
        self::assertSame(
            ['name' => 'children_text', 'type' => 'string[]', 'optional' => true],
            $this->findField($this->sut->getFields(), 'children_text'),
        );
    }

    /** @param array<int, array<string, mixed>> $fields */
    private function findField(array $fields, string $name): array
    {
        foreach ($fields as $field) {
            if ($field['name'] === $name) {
                return $field;
            }
        }

        self::fail("Field '{$name}' not found in schema fields");
    }
}
