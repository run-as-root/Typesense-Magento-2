<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Listing;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductSchemaProviderInterface;
use RunAsRoot\TypeSense\Model\Listing\FacetConfigBuilder;

final class FacetConfigBuilderTest extends TestCase
{
    private ProductSchemaProviderInterface&Stub $schemaProvider;
    private EavConfig&Stub $eavConfig;

    protected function setUp(): void
    {
        $this->schemaProvider = $this->createStub(ProductSchemaProviderInterface::class);
        $this->eavConfig = $this->createStub(EavConfig::class);
    }

    private function createSubject(TypeSenseConfigInterface $config): FacetConfigBuilder
    {
        return new FacetConfigBuilder(
            $config,
            $this->schemaProvider,
            $this->eavConfig,
        );
    }

    public function test_unsupported_facet_types_fall_back_to_dropdown_price_is_always_a_slider_and_labels_use_store_label_or_code(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('getFacetFilters')->willReturn([
            'color', 'size', 'volume', 'in_stock', 'price', 'visibility', 'sales_count',
        ]);
        $config->method('getFacetTypes')->with(1)->willReturn([
            'color' => ['type' => 'slider', 'searchable' => true],
            'size' => ['type' => 'checkbox', 'searchable' => true],
            'volume' => ['type' => 'slider', 'searchable' => false],
            'in_stock' => ['type' => 'checkbox', 'searchable' => true],
            'price' => ['type' => 'dropdown', 'searchable' => true],
        ]);
        $this->schemaProvider->method('getFields')->willReturn([
            ['name' => 'in_stock', 'type' => 'bool', 'facet' => true],
            ['name' => 'color', 'type' => 'string', 'facet' => true],
            ['name' => 'size', 'type' => 'string[]', 'facet' => true],
            ['name' => 'volume', 'type' => 'float', 'facet' => true],
            ['name' => 'price', 'type' => 'float', 'facet' => true],
            ['name' => 'visibility', 'type' => 'int32', 'facet' => true],
            ['name' => 'category_ids', 'type' => 'int32[]'],
            ['name' => 'sales_count', 'type' => 'int64', 'facet' => true],
        ]);
        $color = $this->createMock(Attribute::class);
        $color->method('getId')->willReturn(93);
        $color->method('getStoreLabel')->with(1)->willReturn('Farbe');
        $missing = $this->createStub(Attribute::class);
        $missing->method('getId')->willReturn(null);
        $this->eavConfig->method('getAttribute')->willReturnCallback(
            static fn (string $entityType, string $code): Attribute => $code === 'color' ? $color : $missing,
        );

        self::assertSame([
            // The listing state holds one range (price), a checkbox needs a bool field; value search only exists on
            // dropdowns. A numeric field carries its Typesense type, so its values are filtered unquoted.
            ['field' => 'color', 'label' => 'Farbe', 'type' => 'dropdown', 'searchable' => true, 'boolean' => false, 'numeric' => false],
            ['field' => 'size', 'label' => 'Size', 'type' => 'dropdown', 'searchable' => true, 'boolean' => false, 'numeric' => false],
            ['field' => 'volume', 'label' => 'Volume', 'type' => 'dropdown', 'searchable' => false, 'boolean' => false, 'numeric' => 'float'],
            ['field' => 'in_stock', 'label' => 'Availability', 'type' => 'checkbox', 'searchable' => false, 'boolean' => true, 'numeric' => false],
            ['field' => 'price', 'label' => 'Price', 'type' => 'slider', 'searchable' => false, 'boolean' => false, 'numeric' => 'float'],
            ['field' => 'visibility', 'label' => 'Visibility', 'type' => 'dropdown', 'searchable' => false, 'boolean' => false, 'numeric' => 'int32'],
            ['field' => 'sales_count', 'label' => 'Sales Count', 'type' => 'dropdown', 'searchable' => false, 'boolean' => false, 'numeric' => 'int64'],
        ], $this->createSubject($config)->build(1));
    }

    public function test_facets_missing_from_the_schema_or_not_faceted_are_dropped(): void
    {
        // Typesense answers facet_by or filter_by on such a field with a 400, which fails the whole listing search.
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getFacetFilters')->willReturn(['weight', 'color', 'category_ids']);
        $config->method('getFacetTypes')->willReturn([]);
        $this->schemaProvider->method('getFields')->willReturn([
            ['name' => 'color', 'type' => 'string', 'facet' => true],
            ['name' => 'category_ids', 'type' => 'int32[]'],
        ]);
        $this->eavConfig->method('getAttribute')->willReturn($this->createStub(Attribute::class));

        self::assertSame(['color'], array_column($this->createSubject($config)->build(1), 'field'));
    }

    public function test_search_page_drops_attributes_not_used_in_search_results_layered_navigation(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getFacetFilters')->willReturn(['color', 'taste', 'price', 'in_stock']);
        $config->method('getFacetTypes')->willReturn([]);
        $this->schemaProvider->method('getFields')->willReturn([
            ['name' => 'color', 'type' => 'string[]', 'facet' => true],
            ['name' => 'taste', 'type' => 'string[]', 'facet' => true],
            ['name' => 'price', 'type' => 'float', 'facet' => true],
            ['name' => 'in_stock', 'type' => 'bool', 'facet' => true],
        ]);
        $attributes = [
            'color' => $this->createAttribute(93, '0'),
            'taste' => $this->createAttribute(94, '1'),
            'price' => $this->createAttribute(77, '0'),
        ];
        $this->eavConfig->method('getAttribute')->willReturnCallback(
            fn (string $entityType, string $code): Attribute => $attributes[$code] ?? $this->createAttribute(null, '0'),
        );

        $sut = $this->createSubject($config);

        self::assertSame(['taste', 'in_stock'], array_column($sut->build(1, true), 'field'));
        self::assertSame(['color', 'taste', 'price', 'in_stock'], array_column($sut->build(1), 'field'));
    }

    public function test_category_fields_in_the_facet_filters_are_left_to_the_category_facet(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getFacetFilters')->willReturn(['categories.lvl0', 'color', 'category_ids', 'categories.lvl2']);
        $config->method('getFacetTypes')->willReturn([]);
        $this->schemaProvider->method('getFields')->willReturn([
            ['name' => 'color', 'type' => 'string[]', 'facet' => true],
            ['name' => 'category_ids', 'type' => 'int32[]', 'facet' => true],
            ['name' => 'categories.lvl0', 'type' => 'string[]', 'facet' => true],
            ['name' => 'categories.lvl2', 'type' => 'string[]', 'facet' => true],
        ]);
        $this->eavConfig->method('getAttribute')->willReturn($this->createAttribute(93, '1'));

        $sut = $this->createSubject($config);

        self::assertSame(['color'], array_column($sut->build(1), 'field'));
        self::assertSame(['color'], array_column($sut->build(1, true), 'field'));
    }

    public function test_search_page_keeps_an_attribute_whose_flag_is_not_loaded(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getFacetFilters')->willReturn(['color']);
        $config->method('getFacetTypes')->willReturn([]);
        $this->schemaProvider->method('getFields')->willReturn([['name' => 'color', 'type' => 'string[]', 'facet' => true]]);
        $this->eavConfig->method('getAttribute')->willReturn($this->createAttribute(93, null));

        self::assertSame(['color'], array_column($this->createSubject($config)->build(1, true), 'field'));
    }

    private function createAttribute(?int $id, ?string $filterableInSearch): Attribute&Stub
    {
        $attribute = $this->createStub(Attribute::class);
        $attribute->method('getId')->willReturn($id);
        $attribute->method('getStoreLabel')->willReturn('Label');
        $attribute->method('getData')->willReturnMap([['is_filterable_in_search', null, $filterableInSearch]]);

        return $attribute;
    }

    public function test_extra_facet_field_label(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getFacetFilters')->willReturn(['is_on_sale']);
        $config->method('getFacetTypes')->willReturn([]);
        $this->schemaProvider->method('getFields')->willReturn([
            ['name' => 'is_on_sale', 'type' => 'bool', 'facet' => true],
        ]);
        $missing = $this->createStub(Attribute::class);
        $missing->method('getId')->willReturn(null);
        $this->eavConfig->method('getAttribute')->willReturn($missing);
        $sut = new FacetConfigBuilder($config, $this->schemaProvider, $this->eavConfig, ['is_on_sale' => 'On Sale']);

        self::assertSame('On Sale', $sut->build(1)[0]['label']);
    }
}
