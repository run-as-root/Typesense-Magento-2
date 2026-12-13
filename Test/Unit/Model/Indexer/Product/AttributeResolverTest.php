<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product\Attribute\Collection;
use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\AttributeResolver;
use RunAsRoot\TypeSense\Model\Indexer\Product\SortableAttributeProvider;

final class AttributeResolverTest extends TestCase
{
    private AttributeResolver $sut;

    protected function setUp(): void
    {
        $material = $this->createStub(Attribute::class);
        $material->method('getAttributeCode')->willReturn('material');
        $material->method('getFrontendInput')->willReturn('multiselect');
        $color = $this->createStub(Attribute::class);
        $color->method('getAttributeCode')->willReturn('color');
        $color->method('getFrontendInput')->willReturn('select');

        $collection = $this->createStub(Collection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$material, $color]));
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(['material', 'color']);

        $this->sut = new AttributeResolver($factory, $config, $this->createStub(SortableAttributeProvider::class));
    }

    public function test_multiselect_attribute_is_indexed_as_label_array(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getAttributeText')->willReturnMap([
            ['material', ['Wood', 'Glass']],
            ['color', 'Red'],
        ]);

        self::assertSame(['material' => ['Wood', 'Glass'], 'color' => ['Red']], $this->sut->getExtraAttributes($product));
    }

    public function test_multiselect_with_single_option_is_still_an_array(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getAttributeText')->willReturnMap([
            ['material', 'Wood'],
            ['color', false],
        ]);

        self::assertSame(['material' => ['Wood']], $this->sut->getExtraAttributes($product));
    }

    public function test_attributes_named_like_core_document_fields_are_not_extra(): void
    {
        $isNew = $this->createStub(Attribute::class);
        $isNew->method('getAttributeCode')->willReturn('is_new');
        $isNew->method('getFrontendInput')->willReturn('boolean');
        $categoryIds = $this->createStub(Attribute::class);
        $categoryIds->method('getAttributeCode')->willReturn('category_ids');
        $categoryIds->method('getFrontendInput')->willReturn('text');
        $color = $this->createStub(Attribute::class);
        $color->method('getAttributeCode')->willReturn('color');
        $color->method('getFrontendInput')->willReturn('select');
        $collection = $this->createStub(Collection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$isNew, $categoryIds, $color]));
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(['is_new', 'category_ids', 'color']);
        $product = $this->createStub(Product::class);
        $product->method('getAttributeText')->willReturnMap([['is_new', 'Yes'], ['color', 'Red']]);
        $product->method('getData')->willReturn('5');

        $resolver = new AttributeResolver($factory, $config, $this->createStub(SortableAttributeProvider::class));
        $extra = $resolver->getExtraAttributes($product);

        self::assertSame(['color' => ['Red']], $extra);
    }

    public function test_text_attribute_values_are_a_single_string_in_a_list(): void
    {
        $abv = $this->createStub(Attribute::class);
        $abv->method('getAttributeCode')->willReturn('abv');
        $abv->method('getFrontendInput')->willReturn('text');
        $empty = $this->createStub(Attribute::class);
        $empty->method('getAttributeCode')->willReturn('origin');
        $empty->method('getFrontendInput')->willReturn('text');
        $collection = $this->createStub(Collection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$abv, $empty]));
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(['abv', 'origin']);
        $product = $this->createStub(Product::class);
        $product->method('getData')->willReturnMap([['abv', null, 40.5], ['origin', null, '']]);

        $resolver = new AttributeResolver($factory, $config, $this->createStub(SortableAttributeProvider::class));
        self::assertSame(['abv' => ['40.5']], $resolver->getExtraAttributes($product));
    }

    public function test_sortable_attributes_are_loaded_next_to_the_additional_attributes(): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $collection->expects(self::once())
            ->method('addFieldToFilter')
            ->with('attribute_code', ['in' => ['color', 'volume_percent']]);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn(['color', 'volume_percent']);
        $sortableAttributes = $this->createStub(SortableAttributeProvider::class);
        $sortableAttributes->method('getSortableAttributes')->willReturn(['volume_percent' => 'float']);

        $resolver = new AttributeResolver($factory, $config, $sortableAttributes);
        $resolver->getExtraAttributes($this->createStub(Product::class));
    }

    public function test_sortable_attribute_that_is_no_additional_attribute_is_loaded_too(): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $collection->expects(self::once())
            ->method('addFieldToFilter')
            ->with('attribute_code', ['in' => ['volume_percent']]);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $sortableAttributes = $this->createStub(SortableAttributeProvider::class);
        $sortableAttributes->method('getSortableAttributes')->willReturn(['volume_percent' => 'float']);

        $resolver = new AttributeResolver($factory, $config, $sortableAttributes);
        $resolver->getExtraAttributes($this->createStub(Product::class));
    }

    public function test_each_store_gets_the_attributes_of_its_own_sort_options(): void
    {
        $filters = [];
        $factory = $this->createMock(CollectionFactory::class);
        $factory->expects(self::exactly(2))->method('create')->willReturnCallback(function () use (&$filters): Collection {
            $collection = $this->createStub(Collection::class);
            $collection->method('getIterator')->willReturn(new \ArrayIterator([]));
            $collection->method('addFieldToFilter')->willReturnCallback(
                function (string $field, array $condition) use (&$filters, $collection): Collection {
                    $filters[] = $condition['in'];

                    return $collection;
                },
            );

            return $collection;
        });
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('getAdditionalAttributes')->willReturn([]);
        $sortableAttributes = $this->createStub(SortableAttributeProvider::class);
        $sortableAttributes->method('getSortableAttributes')
            ->willReturnOnConsecutiveCalls(['volume_percent' => 'float'], ['volume_percent' => 'float'], ['vintage' => 'float']);
        $sut = new AttributeResolver($factory, $config, $sortableAttributes);

        $sut->getExtraAttributes($this->createStub(Product::class));
        $sut->getExtraAttributes($this->createStub(Product::class));
        $sut->getExtraAttributes($this->createStub(Product::class));

        self::assertSame([['volume_percent'], ['vintage']], $filters);
    }
}
