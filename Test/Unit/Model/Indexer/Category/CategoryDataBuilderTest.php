<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Category;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category\Collection as CategoryCollection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Framework\Url;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Category\CategoryDataBuilder;

final class CategoryDataBuilderTest extends TestCase
{
    private CategoryCollectionFactory&Stub $collectionFactory;
    private StoreManagerInterface&Stub $storeManager;
    private CategoryDataBuilder $sut;

    protected function setUp(): void
    {
        $this->collectionFactory = $this->createStub(CategoryCollectionFactory::class);
        $this->storeManager = $this->createStub(StoreManagerInterface::class);

        $this->sut = new CategoryDataBuilder(
            $this->collectionFactory,
            $this->storeManager,
        );
    }

    public function test_build_returns_document_with_core_fields(): void
    {
        $category = $this->createCategory(
            id: 5,
            name: 'Electronics',
            urlKey: 'electronics',
            path: '1/2/5',
            level: 2,
            productCount: 42,
            isActive: true,
        );

        $category->method('getUrl')->willReturn('https://example.com/electronics.html');
        $category->method('getImageUrl')->willReturn('');
        $category->method('getData')->willReturnMap([
            ['description', null, null],
        ]);

        $document = $this->sut->build($category, 1);

        self::assertSame('5', $document['id']);
        self::assertSame(5, $document['category_id']);
        self::assertSame('Electronics', $document['name']);
        self::assertSame('https://example.com/electronics.html', $document['url']);
        self::assertSame('1/2/5', $document['path']);
        self::assertSame(2, $document['level']);
        self::assertSame(42, $document['product_count']);
        self::assertTrue($document['is_active']);
    }

    public function test_build_includes_description_when_set(): void
    {
        $category = $this->createCategory();
        $category->method('getUrl')->willReturn('');
        $category->method('getImageUrl')->willReturn('');
        $category->method('getData')->willReturnMap([
            ['description', null, '<p>Great electronics category</p>'],
        ]);

        $document = $this->sut->build($category, 1);

        self::assertSame('Great electronics category', $document['description']);
    }

    public function test_build_omits_description_when_null(): void
    {
        $category = $this->createCategory();
        $category->method('getUrl')->willReturn('');
        $category->method('getImageUrl')->willReturn('');
        $category->method('getData')->willReturnMap([
            ['description', null, null],
        ]);

        $document = $this->sut->build($category, 1);

        self::assertArrayNotHasKey('description', $document);
    }

    public function test_build_omits_description_when_empty_string(): void
    {
        $category = $this->createCategory();
        $category->method('getUrl')->willReturn('');
        $category->method('getImageUrl')->willReturn('');
        $category->method('getData')->willReturnMap([
            ['description', null, ''],
        ]);

        $document = $this->sut->build($category, 1);

        self::assertArrayNotHasKey('description', $document);
    }

    public function test_build_strips_html_from_description(): void
    {
        $category = $this->createCategory();
        $category->method('getUrl')->willReturn('');
        $category->method('getImageUrl')->willReturn('');
        $category->method('getData')->willReturnMap([
            ['description', null, '<p>Best <strong>deals</strong> here.</p>'],
        ]);

        $document = $this->sut->build($category, 1);

        self::assertSame('Best deals here.', $document['description']);
    }

    public function test_build_includes_image_url_when_set(): void
    {
        $category = $this->createCategory();
        $category->method('getUrl')->willReturn('');
        $category->method('getImageUrl')->willReturn('https://example.com/cat-image.jpg');
        $category->method('getData')->willReturnMap([
            ['description', null, null],
        ]);

        $document = $this->sut->build($category, 1);

        self::assertSame('https://example.com/cat-image.jpg', $document['image_url']);
    }

    public function test_build_omits_image_url_when_empty(): void
    {
        $category = $this->createCategory();
        $category->method('getUrl')->willReturn('');
        $category->method('getImageUrl')->willReturn('');
        $category->method('getData')->willReturnMap([
            ['description', null, null],
        ]);

        $document = $this->sut->build($category, 1);

        self::assertArrayNotHasKey('image_url', $document);
    }

    public function test_build_resolves_url_in_the_given_store(): void
    {
        $category = $this->createMock(Category::class);
        $category->method('getUrlInstance')->willReturn($this->createStub(Url::class));
        $category->expects(self::once())->method('setData')->with('store_id', 3);
        $category->method('getUrl')->willReturn('');
        $category->method('getImageUrl')->willReturn('');
        $category->method('getData')->willReturnMap([
            ['description', null, null],
        ]);

        $this->sut->build($category, 3);
    }

    public function test_build_scopes_the_shared_url_instance_to_the_store_and_restores_it(): void
    {
        $previousScope = $this->createStub(Store::class);
        $url = $this->createMock(Url::class);
        $url->method('getData')->with('scope')->willReturn($previousScope);
        $scopes = [];
        $url->method('setScope')->willReturnCallback(function (mixed $scope) use ($url, &$scopes): Url {
            $scopes[] = $scope;

            return $url;
        });
        $category = $this->createCategory(url: $url);
        $category->method('getUrl')->willReturnCallback(function () use (&$scopes): string {
            self::assertSame([3], $scopes);

            return 'https://de.example.com/rum.html';
        });
        $category->method('getImageUrl')->willReturn('');
        $category->method('getData')->willReturnMap([
            ['description', null, null],
        ]);

        $document = $this->sut->build($category, 3);

        self::assertSame('https://de.example.com/rum.html', $document['url']);
        self::assertSame([3, $previousScope], $scopes);
    }

    public function test_get_category_collection_filters_active_categories(): void
    {
        $collection = $this->createMock(CategoryCollection::class);
        $this->useCollection($collection);

        $collection->expects(self::once())
            ->method('addAttributeToFilter')
            ->with('is_active', ['eq' => 1]);

        $this->sut->getCategoryCollection([], 1);
    }

    public function test_get_category_collection_restricts_to_store_root_subtree(): void
    {
        $collection = $this->createStub(CategoryCollection::class);
        $this->useCollection($collection, storeId: 3, rootCategoryId: 42);
        $calls = $this->recordFieldFilters($collection);

        $this->sut->getCategoryCollection([], 3);

        self::assertContains(['path', ['like' => '1/42/%']], $calls->getArrayCopy());
    }

    public function test_get_category_collection_keeps_store_root_filter_for_entity_ids(): void
    {
        $collection = $this->createStub(CategoryCollection::class);
        $this->useCollection($collection, storeId: 3, rootCategoryId: 42);
        $calls = $this->recordFieldFilters($collection);

        // Ids from another root must not be yielded, so a partial reindex deletes them from this store.
        $this->sut->getCategoryCollection([5, 900], 3);

        self::assertContains(['path', ['like' => '1/42/%']], $calls->getArrayCopy());
    }

    public function test_get_category_collection_excludes_root_categories(): void
    {
        $collection = $this->createStub(CategoryCollection::class);
        $this->useCollection($collection);
        $calls = $this->recordFieldFilters($collection);

        $this->sut->getCategoryCollection([], 1);

        self::assertContains(['level', ['gteq' => 2]], $calls->getArrayCopy());
    }

    public function test_get_category_collection_filters_by_entity_ids_when_provided(): void
    {
        $collection = $this->createStub(CategoryCollection::class);
        $this->useCollection($collection);
        $calls = $this->recordFieldFilters($collection);

        $this->sut->getCategoryCollection([1, 2, 3], 1);

        self::assertContains(['entity_id', ['in' => [1, 2, 3]]], $calls->getArrayCopy());
    }

    public function test_get_category_collection_does_not_filter_entity_ids_when_empty(): void
    {
        $collection = $this->createStub(CategoryCollection::class);
        $this->useCollection($collection);
        $calls = $this->recordFieldFilters($collection);

        $this->sut->getCategoryCollection([], 1);

        self::assertNotContains('entity_id', array_column($calls->getArrayCopy(), 0));
    }

    public function test_get_category_collection_sets_store_id(): void
    {
        $collection = $this->createMock(CategoryCollection::class);
        $this->useCollection($collection, storeId: 3);

        $collection->expects(self::once())
            ->method('setStoreId')
            ->with(3);

        $this->sut->getCategoryCollection([], 3);
    }

    private function useCollection(CategoryCollection $collection, int $storeId = 1, int $rootCategoryId = 2): void
    {
        $this->collectionFactory->method('create')->willReturn($collection);

        $store = $this->createStub(Store::class);
        $store->method('getRootCategoryId')->willReturn($rootCategoryId);
        $this->storeManager->method('getStore')->willReturnMap([[$storeId, $store]]);
    }

    /**
     * @return \ArrayObject<int, array{0: string, 1: mixed}>
     */
    private function recordFieldFilters(CategoryCollection&Stub $collection): \ArrayObject
    {
        /** @var \ArrayObject<int, array{string, mixed}> $calls */
        $calls = new \ArrayObject();
        $collection->method('addFieldToFilter')
            ->willReturnCallback(function (string $field, mixed $condition) use ($collection, $calls): CategoryCollection {
                $calls[] = [$field, $condition];
                return $collection;
            });

        return $calls;
    }

    /**
     * @return Category&Stub
     */
    private function createCategory(
        int $id = 1,
        string $name = 'Test Category',
        string $urlKey = 'test-category',
        string $path = '1/2/1',
        int $level = 2,
        int $productCount = 10,
        bool $isActive = true,
        ?Url $url = null,
    ): Category&Stub {
        $category = $this->createStub(Category::class);
        $category->method('getUrlInstance')->willReturn($url ?? $this->createStub(Url::class));
        $category->method('getId')->willReturn($id);
        $category->method('getName')->willReturn($name);
        $category->method('getUrlKey')->willReturn($urlKey);
        $category->method('getPath')->willReturn($path);
        $category->method('getLevel')->willReturn($level);
        $category->method('getProductCount')->willReturn($productCount);
        $category->method('getIsActive')->willReturn($isActive);

        return $category;
    }
}
