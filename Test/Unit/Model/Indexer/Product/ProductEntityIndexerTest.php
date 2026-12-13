<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\CategoryPositionResolver;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductDataBuilder;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductEntityIndexer;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductSchemaProviderInterface;

final class ProductEntityIndexerTest extends TestCase
{
    private ProductDataBuilder&MockObject $dataBuilder;
    private ProductSchemaProviderInterface&MockObject $schemaProvider;
    private CategoryPositionResolver&MockObject $positionResolver;
    private TypeSenseConfigInterface $config;
    private ProductEntityIndexer $sut;

    protected function setUp(): void
    {
        $this->dataBuilder = $this->createMock(ProductDataBuilder::class);
        $this->schemaProvider = $this->createMock(ProductSchemaProviderInterface::class);
        $this->positionResolver = $this->createMock(CategoryPositionResolver::class);
        $this->positionResolver->method('toFields')->willReturn([]);

        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('getBatchSize')->willReturn(2);
        $this->sut = new ProductEntityIndexer($this->dataBuilder, $this->schemaProvider, $this->positionResolver, $this->config);
    }

    public function test_products_without_a_document_are_not_yielded(): void
    {
        $indexed = $this->createMock(Product::class);
        $skipped = $this->createMock(Product::class);
        $collection = $this->createMock(ProductCollection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$skipped, $indexed]));
        $collection->method('getItems')->willReturn([]);
        $this->dataBuilder->method('getProductCollection')->with([5, 6], 2)->willReturn($collection);
        $this->dataBuilder->method('build')->willReturnMap([[$skipped, 2, null], [$indexed, 2, ['id' => '6']]]);

        self::assertSame([['id' => '6']], iterator_to_array($this->sut->buildDocuments([5, 6], 2), false));
    }

    public function test_children_of_the_batch_are_preloaded_before_documents_are_built(): void
    {
        $product = $this->createMock(Product::class);
        $collection = $this->createMock(ProductCollection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$product]));
        $collection->method('getItems')->willReturn([]);
        $this->dataBuilder->method('getProductCollection')->willReturn($collection);
        $calls = [];
        $this->dataBuilder->expects(self::once())->method('preloadChildren')->with($collection, 2)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'preload';
            });
        $this->dataBuilder->method('build')->willReturnCallback(static function () use (&$calls): array {
            $calls[] = 'build';

            return ['id' => '1'];
        });

        iterator_to_array($this->sut->buildDocuments([1], 2), false);

        self::assertSame(['preload', 'build'], $calls);
    }

    public function test_cross_sells_of_the_batch_are_preloaded_before_documents_are_built(): void
    {
        $product = $this->createMock(Product::class);
        $collection = $this->createMock(ProductCollection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$product]));
        $collection->method('getItems')->willReturn([]);
        $this->dataBuilder->method('getProductCollection')->willReturn($collection);
        $calls = [];
        $this->dataBuilder->expects(self::once())->method('preloadCrossSells')->with($collection)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'preload';
            });
        $this->dataBuilder->method('build')->willReturnCallback(static function () use (&$calls): array {
            $calls[] = 'build';

            return ['id' => '1'];
        });

        iterator_to_array($this->sut->buildDocuments([1], 2), false);

        self::assertSame(['preload', 'build'], $calls);
    }

    public function test_sales_counts_of_the_batch_are_preloaded_before_documents_are_built(): void
    {
        $product = $this->createMock(Product::class);
        $collection = $this->createMock(ProductCollection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$product]));
        $collection->method('getItems')->willReturn([]);
        $this->dataBuilder->method('getProductCollection')->willReturn($collection);
        $calls = [];
        $this->dataBuilder->expects(self::once())->method('preloadSalesCounts')->with($collection, 2)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'preload';
            });
        $this->dataBuilder->method('build')->willReturnCallback(static function () use (&$calls): array {
            $calls[] = 'build';

            return ['id' => '1'];
        });

        iterator_to_array($this->sut->buildDocuments([1], 2), false);

        self::assertSame(['preload', 'build'], $calls);
    }

    public function test_collection_settings_come_from_the_schema_provider(): void
    {
        $this->schemaProvider->method('getCollectionSettings')->willReturn(['enable_nested_fields' => true]);

        self::assertSame(['enable_nested_fields' => true], $this->sut->getCollectionSettings());
    }

    public function test_category_positions_of_the_batch_are_loaded_once_and_added_to_each_document(): void
    {
        $first = $this->createMock(Product::class);
        $first->method('getId')->willReturn('5');
        $second = $this->createMock(Product::class);
        $second->method('getId')->willReturn('6');
        $collection = $this->createMock(ProductCollection::class);
        $collection->method('getItems')->willReturn([5 => $first, 6 => $second]);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$first, $second]));
        $this->dataBuilder->method('getProductCollection')->willReturn($collection);
        $this->dataBuilder->method('build')->willReturnMap([
            [$first, 2, ['id' => '5', 'category_ids' => [10]]],
            [$second, 2, ['id' => '6', 'category_ids' => []]],
        ]);
        $positionResolver = $this->createMock(CategoryPositionResolver::class);
        $positionResolver->expects(self::once())->method('load')->with([5, 6])->willReturn([5 => [10 => 3]]);
        $positionResolver->method('toFields')->willReturnMap([
            [[10 => 3], [10], ['category_position_10' => 3]],
            [[], [], []],
        ]);
        $sut = new ProductEntityIndexer($this->dataBuilder, $this->schemaProvider, $positionResolver, $this->config);

        self::assertSame(
            [
                ['id' => '5', 'category_ids' => [10], 'category_position_10' => 3],
                ['id' => '6', 'category_ids' => []],
            ],
            iterator_to_array($sut->buildDocuments([5, 6], 2), false),
        );
    }

    public function test_schema_adds_the_category_position_fields(): void
    {
        $this->schemaProvider->method('getFields')->willReturn([['name' => 'id', 'type' => 'string']]);
        $this->positionResolver->method('getSchemaField')->willReturn(
            ['name' => 'category_position_.*', 'type' => 'int32', 'optional' => true, 'sort' => true],
        );

        self::assertSame(
            [
                ['name' => 'id', 'type' => 'string'],
                ['name' => 'category_position_.*', 'type' => 'int32', 'optional' => true, 'sort' => true],
            ],
            $this->sut->getSchemaFields(),
        );
    }

    public function test_full_reindex_seeks_in_bounded_collections(): void
    {
        $batches = [];
        foreach ([[10, 11], [14]] as $i => $ids) {
            $products = [];
            foreach ($ids as $id) {
                $product = $this->createMock(Product::class);
                $product->method('getId')->willReturn((string) $id);
                $products[$id] = $product;
            }
            $select = $this->createMock(\Magento\Framework\DB\Select::class);
            $select->expects(self::once())->method('where')->with('e.entity_id > ?', $i ? 11 : 0)->willReturnSelf();
            $select->expects(self::once())->method('order')->with('e.entity_id ASC');
            $collection = $this->createMock(ProductCollection::class);
            $collection->method('getSelect')->willReturn($select);
            $collection->expects(self::once())->method('setPageSize')->with(2);
            $collection->method('getItems')->willReturn($products);
            $collection->method('getIterator')->willReturn(new \ArrayIterator($products));
            $collection->expects(self::once())->method('clear');
            $batches[] = $collection;
        }
        $this->dataBuilder->method('getProductCollection')->willReturnOnConsecutiveCalls(...$batches);
        $this->dataBuilder->method('build')->willReturnCallback(fn ($p) => ['id' => $p->getId()]);
        self::assertSame(['10', '11', '14'], array_column(iterator_to_array($this->sut->buildDocuments([], 2), false), 'id'));
    }
}
