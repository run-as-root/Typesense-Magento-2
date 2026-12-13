<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface;
use Magento\GroupedProduct\Model\Product\Type\Grouped;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\AttributeResolverInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\CategoryResolverInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\Decompound\CatalogWordsProvider;
use RunAsRoot\TypeSense\Model\Indexer\Product\Decompound\CompoundTailExtractor;
use RunAsRoot\TypeSense\Model\Indexer\Product\Decompound\NameDecompounder;
use RunAsRoot\TypeSense\Model\Indexer\Product\Decompound\SplitterProvider;
use RunAsRoot\TypeSense\Model\Indexer\Product\ImageResolverInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\NewProductResolverInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\PriceCalculatorInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductDataBuilder;
use RunAsRoot\TypeSense\Model\Indexer\Product\Recommended\RecommendedScoreCalculator;
use RunAsRoot\TypeSense\Model\Indexer\Product\Resolver\CompositeChildrenDataResolver;
use RunAsRoot\TypeSense\Model\Indexer\Product\Resolver\CrossSellResolver;
use RunAsRoot\TypeSense\Model\Indexer\Product\Resolver\GroupedChildrenResolver;
use RunAsRoot\TypeSense\Model\Indexer\Product\Resolver\SalableResolverInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\ReviewResolverInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\SalesCountResolverInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\SortableAttributeProvider;
use RunAsRoot\TypeSense\Model\Indexer\Product\UrlResolverInterface;

final class ProductDataBuilderTest extends TestCase
{
    private AttributeResolverInterface&Stub $attributeResolver;
    private PriceCalculatorInterface&Stub $priceCalculator;
    private ImageResolverInterface&Stub $imageResolver;
    private SalableResolverInterface&Stub $salableResolver;
    private CategoryResolverInterface&Stub $categoryResolver;
    private UrlResolverInterface&Stub $urlResolver;
    private ProductCollectionFactory&Stub $collectionFactory;
    private SalesCountResolverInterface&Stub $salesCountResolver;
    private ReviewResolverInterface&Stub $reviewResolver;
    private StoreManagerInterface&Stub $storeManager;
    private TypeSenseConfigInterface&Stub $config;
    private SplitterProvider&Stub $splitterProvider;
    private CatalogWordsProvider&Stub $catalogWordsProvider;
    private ?NameDecompounder $nameDecompounder = null;
    private NewProductResolverInterface&Stub $newProductResolver;
    private CompositeChildrenDataResolver&Stub $compositeChildrenResolver;
    private CrossSellResolver&Stub $crossSellResolver;
    private SortableAttributeProvider&Stub $sortableAttributes;
    private ManagerInterface&Stub $eventManager;
    private LoggerInterface&Stub $logger;
    private RecommendedScoreCalculator&Stub $recommendedScoreCalculator;

    protected function setUp(): void
    {
        $this->attributeResolver = $this->createStub(AttributeResolverInterface::class);
        $this->priceCalculator = $this->createStub(PriceCalculatorInterface::class);
        $this->imageResolver = $this->createStub(ImageResolverInterface::class);
        $this->salableResolver = $this->createStub(SalableResolverInterface::class);
        $this->categoryResolver = $this->createStub(CategoryResolverInterface::class);
        $this->urlResolver = $this->createStub(UrlResolverInterface::class);
        $this->collectionFactory = $this->createStub(ProductCollectionFactory::class);
        $this->salesCountResolver = $this->createStub(SalesCountResolverInterface::class);

        $this->reviewResolver = $this->createStub(ReviewResolverInterface::class);
        $this->reviewResolver->method('getRatingSummary')->willReturn(0);
        $this->reviewResolver->method('getReviewCount')->willReturn(0);

        $store = $this->createStub(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(1);
        $this->storeManager = $this->createStub(StoreManagerInterface::class);
        $this->storeManager->method('getStore')->willReturn($store);

        $this->config = $this->createStub(TypeSenseConfigInterface::class);
        $this->splitterProvider = $this->createStub(SplitterProvider::class);
        $this->catalogWordsProvider = $this->createStub(CatalogWordsProvider::class);
        $this->newProductResolver = $this->createStub(NewProductResolverInterface::class);
        $this->compositeChildrenResolver = $this->createStub(CompositeChildrenDataResolver::class);
        $this->crossSellResolver = $this->createStub(CrossSellResolver::class);
        $this->sortableAttributes = $this->createStub(SortableAttributeProvider::class);
        $this->eventManager = $this->createStub(ManagerInterface::class);
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->recommendedScoreCalculator = $this->createStub(RecommendedScoreCalculator::class);
    }

    public function test_build_returns_document_with_core_fields(): void
    {
        $product = $this->createProduct(
            id: 42,
            sku: 'TEST-SKU-001',
            name: 'Test Product',
            typeId: 'simple',
            visibility: 4,
            createdAt: '2024-01-15 10:00:00',
            updatedAt: '2024-06-20 15:30:00',
        );

        $this->priceCalculator = $this->createMock(PriceCalculatorInterface::class);
        $this->priceCalculator->method('getFinalPrice')->with($product)->willReturn(99.99);
        $this->imageResolver = $this->createMock(ImageResolverInterface::class);
        $this->imageResolver->method('getImageUrl')->with($product)->willReturn('https://example.com/image.jpg');
        $this->salableResolver = $this->createMock(SalableResolverInterface::class);
        $this->salableResolver->method('isSalable')->with($product, 1)->willReturn(true);
        $this->urlResolver = $this->createMock(UrlResolverInterface::class);
        $this->urlResolver->method('getProductUrl')->with($product)->willReturn('https://example.com/test-product.html');
        $this->categoryResolver = $this->createMock(CategoryResolverInterface::class);
        $this->categoryResolver->method('getCategoryData')->with($product)->willReturn([
            'categories' => ['Electronics', 'Phones'],
            'category_ids' => [3, 7],
            'categories.lvl0' => ['Electronics'],
            'categories.lvl1' => ['Electronics > Phones'],
            'categories.lvl2' => [],
        ]);
        $this->attributeResolver = $this->createMock(AttributeResolverInterface::class);
        $this->attributeResolver->method('getExtraAttributes')->with($product)->willReturn([]);

        $product->method('getData')->willReturnMap([
            ['description', null, 'A detailed description'],
            ['short_description', null, 'A short description'],
        ]);

        $document = $this->buildSut()->build($product, 1);

        self::assertSame('42', $document['id']);
        self::assertSame(42, $document['product_id']);
        self::assertSame('TEST-SKU-001', $document['sku']);
        self::assertSame('Test Product', $document['name']);
        self::assertSame('simple', $document['type_id']);
        self::assertSame(4, $document['visibility']);
        self::assertSame(99.99, $document['price']);
        self::assertTrue($document['in_stock']);
        self::assertSame('https://example.com/image.jpg', $document['image_url']);
        self::assertSame('https://example.com/test-product.html', $document['url']);
        self::assertSame(['Electronics', 'Phones'], $document['categories']);
        self::assertSame([3, 7], $document['category_ids']);
        self::assertSame(['Electronics'], $document['categories.lvl0']);
        self::assertSame(['Electronics > Phones'], $document['categories.lvl1']);
    }

    public function test_build_merges_extra_attributes(): void
    {
        $product = $this->createProduct();

        $this->priceCalculator->method('getFinalPrice')->willReturn(99.99);
        $this->imageResolver->method('getImageUrl')->willReturn('');
        $this->salableResolver->method('isSalable')->willReturn(true);
        $this->urlResolver->method('getProductUrl')->willReturn('');
        $this->categoryResolver->method('getCategoryData')->willReturn([
            'categories' => [],
            'category_ids' => [],
            'categories.lvl0' => [],
            'categories.lvl1' => [],
            'categories.lvl2' => [],
        ]);
        $this->attributeResolver->method('getExtraAttributes')->willReturn([
            'color' => 'Red',
            'size' => 'Large',
        ]);
        $product->method('getData')->willReturn(null);

        $document = $this->buildSut()->build($product, 1);

        self::assertSame('Red', $document['color']);
        self::assertSame('Large', $document['size']);
    }

    public function test_build_converts_timestamps_to_unix_int(): void
    {
        $product = $this->createProduct(
            createdAt: '2024-01-15 10:00:00',
            updatedAt: '2024-06-20 15:30:00',
        );

        $this->priceCalculator->method('getFinalPrice')->willReturn(0.0);
        $this->imageResolver->method('getImageUrl')->willReturn('');
        $this->salableResolver->method('isSalable')->willReturn(false);
        $this->urlResolver->method('getProductUrl')->willReturn('');
        $this->categoryResolver->method('getCategoryData')->willReturn([
            'categories' => [],
            'category_ids' => [],
            'categories.lvl0' => [],
            'categories.lvl1' => [],
            'categories.lvl2' => [],
        ]);
        $this->attributeResolver->method('getExtraAttributes')->willReturn([]);
        $product->method('getData')->willReturn(null);

        $document = $this->buildSut()->build($product, 1);

        self::assertIsInt($document['created_at']);
        self::assertIsInt($document['updated_at']);
        self::assertGreaterThan(0, $document['created_at']);
        self::assertGreaterThan(0, $document['updated_at']);
    }

    public function test_build_strips_html_from_description(): void
    {
        $product = $this->createProduct();

        $this->priceCalculator->method('getFinalPrice')->willReturn(99.99);
        $this->imageResolver->method('getImageUrl')->willReturn('');
        $this->salableResolver->method('isSalable')->willReturn(true);
        $this->urlResolver->method('getProductUrl')->willReturn('');
        $this->categoryResolver->method('getCategoryData')->willReturn([
            'categories' => [],
            'category_ids' => [],
            'categories.lvl0' => [],
            'categories.lvl1' => [],
            'categories.lvl2' => [],
        ]);
        $this->attributeResolver->method('getExtraAttributes')->willReturn([]);
        $product->method('getData')->willReturnMap([
            ['description', null, '<p>This is a <strong>great</strong> product.</p>'],
            ['short_description', null, null],
        ]);

        $document = $this->buildSut()->build($product, 1);

        self::assertSame('This is a great product.', $document['description']);
    }

    public function test_build_strips_html_from_short_description(): void
    {
        $product = $this->createProduct();

        $this->priceCalculator->method('getFinalPrice')->willReturn(99.99);
        $this->imageResolver->method('getImageUrl')->willReturn('');
        $this->salableResolver->method('isSalable')->willReturn(true);
        $this->urlResolver->method('getProductUrl')->willReturn('');
        $this->categoryResolver->method('getCategoryData')->willReturn([
            'categories' => [],
            'category_ids' => [],
            'categories.lvl0' => [],
            'categories.lvl1' => [],
            'categories.lvl2' => [],
        ]);
        $this->attributeResolver->method('getExtraAttributes')->willReturn([]);
        $product->method('getData')->willReturnMap([
            ['description', null, null],
            ['short_description', null, '<em>Quick</em> summary <br/> here.'],
        ]);

        $document = $this->buildSut()->build($product, 1);

        self::assertSame('Quick summary  here.', $document['short_description']);
    }

    public function test_product_collection_filters_by_store_website(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(7);
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->storeManager->expects(self::once())->method('getStore')->with(3)->willReturn($store);

        $collection = $this->createMock(ProductCollection::class);
        $this->collectionFactory->method('create')->willReturn($collection);
        $collection->expects(self::once())->method('addWebsiteFilter')->with(7);

        $this->buildSut()->getProductCollection([], 3);
    }

    public function test_extra_attributes_never_overwrite_core_fields(): void
    {
        $product = $this->createProduct(id: 10);
        $this->categoryResolver->method('getCategoryData')->willReturn([
            'categories' => [], 'category_ids' => [3, 7],
            'categories.lvl0' => [], 'categories.lvl1' => [], 'categories.lvl2' => [],
        ]);
        $this->newProductResolver->method('isNew')->willReturn(true);
        $this->attributeResolver->method('getExtraAttributes')->willReturn([
            'is_new' => 'Yes',
            'category_ids' => '99',
            'color' => 'Red',
        ]);

        $document = $this->buildSut()->build($product, 1);

        self::assertTrue($document['is_new']);
        self::assertSame([3, 7], $document['category_ids']);
        self::assertSame('Red', $document['color']);
    }

    public function test_build_marks_product_new_from_news_date_resolver(): void
    {
        $product = $this->createProduct(id: 10);
        $this->categoryResolver->method('getCategoryData')->willReturn([
            'categories' => [], 'category_ids' => [],
            'categories.lvl0' => [], 'categories.lvl1' => [], 'categories.lvl2' => [],
        ]);
        $this->attributeResolver->method('getExtraAttributes')->willReturn([]);
        $this->newProductResolver = $this->createMock(NewProductResolverInterface::class);
        $this->newProductResolver->expects(self::once())->method('isNew')->with($product, 2)->willReturn(true);

        $document = $this->buildSut()->build($product, 2);

        self::assertTrue($document['is_new']);
    }

    public function test_build_adds_recommended_score_before_the_document_event(): void
    {
        $product = $this->createProduct(sku: 'SKU-1');
        $this->stubEmptyProductData($product);
        $this->newProductResolver->method('isNew')->willReturn(true);
        $this->recommendedScoreCalculator = $this->createMock(RecommendedScoreCalculator::class);
        $this->recommendedScoreCalculator->expects(self::once())->method('calculate')
            ->with(
                $product,
                self::callback(static fn (array $document): bool => $document['is_new'] === true),
                3,
            )
            ->willReturn(4200);
        $eventDocument = null;
        $this->eventManager->method('dispatch')->willReturnCallback(
            static function (string $eventName, array $data) use (&$eventDocument): void {
                if ($eventName === ProductDataBuilder::EVENT_DOCUMENT_BUILD_AFTER) {
                    $eventDocument = $data['transport']->getData('document');
                }
            },
        );

        $document = $this->buildSut()->build($product, 3);

        self::assertSame(4200, $document['recommended_score']);
        self::assertSame(4200, $eventDocument['recommended_score']);
    }

    public function test_build_leaves_out_recommended_score_when_there_is_none(): void
    {
        $product = $this->createProduct(sku: 'SKU-1');
        $this->stubEmptyProductData($product);
        $this->recommendedScoreCalculator->method('calculate')->willReturn(null);

        $document = $this->buildSut()->build($product, 1);

        self::assertArrayNotHasKey('recommended_score', $document);
    }

    public function test_build_dispatches_document_event_with_product_store_and_document(): void
    {
        $product = $this->createProduct(sku: 'SKU-1');
        $this->stubEmptyProductData($product);
        $documentEvents = [];
        $this->eventManager->method('dispatch')->willReturnCallback(
            static function (string $eventName, array $data) use (&$documentEvents): void {
                if ($eventName === ProductDataBuilder::EVENT_DOCUMENT_BUILD_AFTER) {
                    $documentEvents[] = $data;
                }
            },
        );

        $this->buildSut()->build($product, 1);

        self::assertCount(1, $documentEvents);
        self::assertSame($product, $documentEvents[0]['product']);
        self::assertSame(1, $documentEvents[0]['store_id']);
        self::assertInstanceOf(DataObject::class, $documentEvents[0]['transport']);
        self::assertSame('SKU-1', $documentEvents[0]['transport']->getData('document')['sku']);
    }

    public function test_build_uses_category_data_changed_by_observer(): void
    {
        $product = $this->createProduct();
        $this->stubEmptyProductData($product);
        $this->categoryResolver = $this->createStub(CategoryResolverInterface::class);
        $this->categoryResolver->method('getCategoryData')->willReturn([
            'categories' => ['A', 'B'], 'category_ids' => [3, 7],
            'categories.lvl0' => ['A'], 'categories.lvl1' => [], 'categories.lvl2' => [],
        ]);
        $this->eventManager->method('dispatch')->willReturnCallback(
            static function (string $eventName, array $data): void {
                if ($eventName !== ProductDataBuilder::EVENT_CATEGORY_DATA) {
                    return;
                }
                $categoryData = $data['transport']->getData('category_data');
                $categoryData['category_ids'] = [3];
                $data['transport']->setData('category_data', $categoryData);
            },
        );

        $result = $this->buildSut()->build($product, 1);

        self::assertNotContains(7, $result['category_ids']);
        self::assertContains(3, $result['category_ids']);
    }

    public function test_build_keeps_the_document_when_observer_sets_no_array(): void
    {
        $product = $this->createProduct(id: 42);
        $this->stubEmptyProductData($product);
        $this->stubObserverDocument(static fn (array $document): mixed => null);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('warning')->with(self::stringContains('42'));

        $result = $this->buildSut()->build($product, 1);

        self::assertSame('42', $result['id']);
        self::assertSame('SKU-001', $result['sku']);
    }

    /** @return array<string, array{mixed}> */
    public static function unusableCategoryDataProvider(): array
    {
        return [
            'not an array' => [null],
            'key missing' => [['categories' => ['A'], 'category_ids' => [3], 'categories.lvl0' => ['A'], 'categories.lvl1' => []]],
            'key not an array' => [['categories' => 'A', 'category_ids' => [3], 'categories.lvl0' => ['A'], 'categories.lvl1' => [], 'categories.lvl2' => []]],
        ];
    }

    /** @dataProvider unusableCategoryDataProvider */
    #[DataProvider('unusableCategoryDataProvider')]
    public function test_build_keeps_the_category_data_when_observer_leaves_it_unusable(mixed $categoryData): void
    {
        $product = $this->createProduct(id: 42);
        $this->stubEmptyProductData($product);
        $this->categoryResolver = $this->createStub(CategoryResolverInterface::class);
        $this->categoryResolver->method('getCategoryData')->willReturn([
            'categories' => ['A', 'B'], 'category_ids' => [3, 7],
            'categories.lvl0' => ['A'], 'categories.lvl1' => [], 'categories.lvl2' => [],
        ]);
        $this->eventManager->method('dispatch')->willReturnCallback(
            static function (string $eventName, array $data) use ($categoryData): void {
                if ($eventName === ProductDataBuilder::EVENT_CATEGORY_DATA) {
                    $data['transport']->setData('category_data', $categoryData);
                }
            },
        );
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('warning')->with(self::stringContains('42'));

        $result = $this->buildSut()->build($product, 1);

        self::assertSame([3, 7], $result['category_ids']);
        self::assertSame('A, B', $result['categories_text']);
    }

    public function test_collection_event_receives_collection_store_and_ids(): void
    {
        $collection = $this->createStub(ProductCollection::class);
        $this->collectionFactory->method('create')->willReturn($collection);
        $this->eventManager = $this->createMock(ManagerInterface::class);
        $this->eventManager->expects(self::once())->method('dispatch')->with(
            ProductDataBuilder::EVENT_COLLECTION_LOAD_BEFORE,
            ['collection' => $collection, 'store_id' => 2, 'entity_ids' => [5, 6]],
        );

        $this->buildSut()->getProductCollection([5, 6], 2);
    }

    public function test_build_returns_document_changed_by_observer(): void
    {
        $product = $this->createProduct();
        $this->stubEmptyProductData($product);
        $this->stubObserverDocument(static fn (array $document): array => $document + ['uvp_price' => 99.9]);

        $result = $this->buildSut()->build($product, 1);

        self::assertSame(99.9, $result['uvp_price']);
    }

    public function test_build_keeps_core_id_when_observer_drops_it(): void
    {
        $product = $this->createProduct(id: 42);
        $this->stubEmptyProductData($product);
        $this->stubObserverDocument(static fn (array $document): array => ['name' => 'X']);

        $result = $this->buildSut()->build($product, 1);

        self::assertSame('42', $result['id']);
    }

    public function test_decompounding_uses_name_changed_by_observer(): void
    {
        $product = $this->createProduct(name: 'Original');
        $this->stubEmptyProductData($product);
        $this->config->method('isGermanDecompoundingEnabled')->willReturn(true);
        $this->config->method('getDecompoundSkipAttribute')->willReturn('');
        $this->stubObserverDocument(static fn (array $document): array => ['name' => 'Gartenstuhl'] + $document);
        $this->nameDecompounder = $this->createMock(NameDecompounder::class);
        $this->nameDecompounder->expects(self::once())->method('decompound')
            ->with('Gartenstuhl', '', 1)
            ->willReturn('Garten Stuhl');

        $result = $this->buildSut()->build($product, 1);

        self::assertSame('Garten Stuhl', $result['name_decompounded']);
    }

    /** @return array<string, array{callable(array<string, mixed>): array<string, mixed>}> */
    public static function unusableNameProvider(): array
    {
        return [
            'name removed' => [static function (array $document): array {
                unset($document['name']);

                return $document;
            }],
            'name emptied' => [static fn (array $document): array => ['name' => ''] + $document],
            'name not a string' => [static fn (array $document): array => ['name' => ['Gartenstuhl']] + $document],
        ];
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $change
     * @dataProvider unusableNameProvider
     */
    #[DataProvider('unusableNameProvider')]
    public function test_decompounding_is_skipped_when_observer_leaves_no_usable_name(callable $change): void
    {
        $product = $this->createProduct(name: 'Original');
        $this->stubEmptyProductData($product);
        $this->config->method('isGermanDecompoundingEnabled')->willReturn(true);
        $this->stubObserverDocument($change);
        $this->nameDecompounder = $this->createMock(NameDecompounder::class);
        $this->nameDecompounder->expects(self::never())->method('decompound');

        $result = $this->buildSut()->build($product, 1);

        self::assertArrayNotHasKey('name_decompounded', $result);
    }

    /** @param callable(array<string, mixed>): mixed $change */
    private function stubObserverDocument(callable $change): void
    {
        $this->eventManager->method('dispatch')->willReturnCallback(
            static function (string $eventName, array $data) use ($change): void {
                if ($eventName !== ProductDataBuilder::EVENT_DOCUMENT_BUILD_AFTER) {
                    return;
                }
                $data['transport']->setData('document', $change($data['transport']->getData('document')));
            },
        );
    }

    private function buildSut(
        ?SalesCountResolverInterface $salesCountResolver = null,
        ?ReviewResolverInterface $reviewResolver = null,
    ): ProductDataBuilder {
        return new ProductDataBuilder(
            $this->attributeResolver,
            $this->priceCalculator,
            $this->imageResolver,
            $this->salableResolver,
            $this->categoryResolver,
            $this->urlResolver,
            $this->collectionFactory,
            $salesCountResolver ?? $this->salesCountResolver,
            $reviewResolver ?? $this->reviewResolver,
            $this->storeManager,
            $this->config,
            $this->nameDecompounder ?? new NameDecompounder(
                new CompoundTailExtractor($this->splitterProvider),
                $this->catalogWordsProvider,
            ),
            new GroupedChildrenResolver($this->priceCalculator, $this->salableResolver),
            $this->newProductResolver,
            $this->compositeChildrenResolver,
            $this->crossSellResolver,
            $this->sortableAttributes,
            $this->eventManager,
            $this->logger,
            $this->recommendedScoreCalculator,
        );
    }

    public function test_get_product_collection_sets_store_id(): void
    {
        $collection = $this->createMock(ProductCollection::class);
        $this->collectionFactory->method('create')->willReturn($collection);

        $collection->expects(self::once())
            ->method('setStoreId')
            ->with(5);

        $collection->method('addAttributeToSelect');
        $collection->method('addUrlRewrite');
        $collection->method('addAttributeToFilter');

        $this->buildSut()->getProductCollection([], 5);
    }

    public function test_get_product_collection_adds_all_attributes(): void
    {
        $collection = $this->createMock(ProductCollection::class);
        $this->collectionFactory->method('create')->willReturn($collection);

        $collection->method('setStoreId');
        $collection->expects(self::once())
            ->method('addAttributeToSelect')
            ->with('*');
        $collection->method('addUrlRewrite');
        $collection->method('addAttributeToFilter');

        $this->buildSut()->getProductCollection([], 1);
    }

    public function test_get_product_collection_adds_url_rewrite(): void
    {
        $collection = $this->createMock(ProductCollection::class);
        $this->collectionFactory->method('create')->willReturn($collection);

        $collection->method('setStoreId');
        $collection->method('addAttributeToSelect');
        $collection->expects(self::once())
            ->method('addUrlRewrite');
        $collection->method('addAttributeToFilter');

        $this->buildSut()->getProductCollection([], 1);
    }

    public function test_get_product_collection_filters_enabled_status(): void
    {
        $collection = $this->createStub(ProductCollection::class);
        $this->collectionFactory->method('create')->willReturn($collection);

        $collection->method('setStoreId');
        $collection->method('addAttributeToSelect');
        $collection->method('addUrlRewrite');
        $filters = [];
        $collection->method('addAttributeToFilter')->willReturnCallback(
            function (string $attribute, mixed $condition) use (&$filters, $collection): ProductCollection {
                $filters[$attribute] = $condition;

                return $collection;
            },
        );

        $this->buildSut()->getProductCollection([], 1);

        self::assertSame(['eq' => Status::STATUS_ENABLED], $filters['status'] ?? null);
    }

    public function test_product_collection_includes_catalog_only_visibility(): void
    {
        $collection = $this->createStub(ProductCollection::class);
        $this->collectionFactory->method('create')->willReturn($collection);

        $collection->method('setStoreId');
        $collection->method('addAttributeToSelect');
        $collection->method('addUrlRewrite');
        $filters = [];
        $collection->method('addAttributeToFilter')->willReturnCallback(
            function (string $attribute, mixed $condition) use (&$filters, $collection): ProductCollection {
                $filters[$attribute] = $condition;

                return $collection;
            },
        );

        $this->buildSut()->getProductCollection([], 1);

        self::assertSame(
            ['in' => [Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_IN_SEARCH, Visibility::VISIBILITY_BOTH]],
            $filters['visibility'] ?? null,
        );
    }

    public function test_product_collection_does_not_depend_on_category_product_index_for_visibility(): void
    {
        $collection = $this->createMock(ProductCollection::class);
        $this->collectionFactory->method('create')->willReturn($collection);

        $collection->expects(self::never())->method('setVisibility');

        $this->buildSut()->getProductCollection([], 1);
    }

    public function test_get_product_collection_filters_by_entity_ids_when_provided(): void
    {
        $collection = $this->createMock(ProductCollection::class);
        $this->collectionFactory->method('create')->willReturn($collection);

        $collection->method('setStoreId');
        $collection->method('addAttributeToSelect');
        $collection->method('addUrlRewrite');
        $collection->method('addAttributeToFilter');
        $collection->expects(self::once())
            ->method('addFieldToFilter')
            ->with('entity_id', ['in' => [1, 2, 3]]);

        $this->buildSut()->getProductCollection([1, 2, 3], 1);
    }

    public function test_get_product_collection_does_not_filter_by_entity_ids_when_empty(): void
    {
        $collection = $this->createMock(ProductCollection::class);
        $this->collectionFactory->method('create')->willReturn($collection);

        $collection->method('setStoreId');
        $collection->method('addAttributeToSelect');
        $collection->method('addUrlRewrite');
        $collection->method('addAttributeToFilter');
        $collection->expects(self::never())
            ->method('addFieldToFilter');

        $this->buildSut()->getProductCollection([], 1);
    }

    public function test_build_includes_sales_count_from_resolver(): void
    {
        $product = $this->createProduct(id: 10);

        $this->priceCalculator->method('getFinalPrice')->willReturn(0.0);
        $this->imageResolver->method('getImageUrl')->willReturn('');
        $this->salableResolver->method('isSalable')->willReturn(true);
        $this->urlResolver->method('getProductUrl')->willReturn('');
        $this->categoryResolver->method('getCategoryData')->willReturn([
            'categories' => [], 'category_ids' => [],
            'categories.lvl0' => [], 'categories.lvl1' => [], 'categories.lvl2' => [],
        ]);
        $this->attributeResolver->method('getExtraAttributes')->willReturn([]);
        $product->method('getData')->willReturn(null);

        $salesCountResolver = $this->createStub(SalesCountResolverInterface::class);
        $salesCountResolver->method('getSalesCount')->willReturn(42);

        $reviewResolver = $this->createStub(ReviewResolverInterface::class);
        $reviewResolver->method('getRatingSummary')->willReturn(0);
        $reviewResolver->method('getReviewCount')->willReturn(0);

        $sut = $this->buildSut($salesCountResolver, $reviewResolver);

        $document = $sut->build($product, 1);

        self::assertSame(42, $document['sales_count']);
    }

    public function test_build_includes_rating_summary_from_resolver(): void
    {
        $product = $this->createProduct(id: 10);

        $this->priceCalculator->method('getFinalPrice')->willReturn(0.0);
        $this->imageResolver->method('getImageUrl')->willReturn('');
        $this->salableResolver->method('isSalable')->willReturn(true);
        $this->urlResolver->method('getProductUrl')->willReturn('');
        $this->categoryResolver->method('getCategoryData')->willReturn([
            'categories' => [], 'category_ids' => [],
            'categories.lvl0' => [], 'categories.lvl1' => [], 'categories.lvl2' => [],
        ]);
        $this->attributeResolver->method('getExtraAttributes')->willReturn([]);
        $product->method('getData')->willReturn(null);

        $salesCountResolver = $this->createStub(SalesCountResolverInterface::class);
        $salesCountResolver->method('getSalesCount')->willReturn(0);

        $reviewResolver = $this->createStub(ReviewResolverInterface::class);
        $reviewResolver->method('getRatingSummary')->willReturn(80);
        $reviewResolver->method('getReviewCount')->willReturn(0);

        $sut = $this->buildSut($salesCountResolver, $reviewResolver);

        $document = $sut->build($product, 2);

        self::assertSame(80, $document['rating_summary']);
    }

    public function test_build_includes_review_count_from_resolver(): void
    {
        $product = $this->createProduct(id: 10);

        $this->priceCalculator->method('getFinalPrice')->willReturn(0.0);
        $this->imageResolver->method('getImageUrl')->willReturn('');
        $this->salableResolver->method('isSalable')->willReturn(true);
        $this->urlResolver->method('getProductUrl')->willReturn('');
        $this->categoryResolver->method('getCategoryData')->willReturn([
            'categories' => [], 'category_ids' => [],
            'categories.lvl0' => [], 'categories.lvl1' => [], 'categories.lvl2' => [],
        ]);
        $this->attributeResolver->method('getExtraAttributes')->willReturn([]);
        $product->method('getData')->willReturn(null);

        $salesCountResolver = $this->createStub(SalesCountResolverInterface::class);
        $salesCountResolver->method('getSalesCount')->willReturn(0);

        $reviewResolver = $this->createStub(ReviewResolverInterface::class);
        $reviewResolver->method('getRatingSummary')->willReturn(0);
        $reviewResolver->method('getReviewCount')->willReturn(15);

        $sut = $this->buildSut($salesCountResolver, $reviewResolver);

        $document = $sut->build($product, 2);

        self::assertSame(15, $document['review_count']);
    }

    public function test_builder_omits_field_and_never_loads_splitter_when_disabled(): void
    {
        $product = $this->createProduct(name: 'Treppensackkarre bis 200 kg');
        $this->stubEmptyProductData($product);
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('isGermanDecompoundingEnabled')->with(3)->willReturn(false);
        $this->splitterProvider = $this->createMock(SplitterProvider::class);
        $this->splitterProvider->expects(self::never())->method('get');
        $this->catalogWordsProvider = $this->createMock(CatalogWordsProvider::class);
        $this->catalogWordsProvider->expects(self::never())->method('getWords');

        $document = $this->buildSut()->build($product, 3);

        self::assertArrayNotHasKey('name_decompounded', $document);
    }

    public function test_builder_sets_decompounded_name_when_enabled(): void
    {
        $product = $this->createProduct(name: 'Treppensackkarre bis 200 kg');
        $this->stubEmptyProductData($product);
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('isGermanDecompoundingEnabled')->with(3)->willReturn(true);
        $this->config->method('getDecompoundSkipAttribute')->with(3)->willReturn('');
        $this->nameDecompounder = $this->createMock(NameDecompounder::class);
        $this->nameDecompounder->expects(self::once())->method('decompound')
            ->with('Treppensackkarre bis 200 kg', '', 3)
            ->willReturn('Treppensackkarre Sackkarre Karre bis 200 kg');

        $document = $this->buildSut()->build($product, 3);

        self::assertSame('Treppensackkarre Sackkarre Karre bis 200 kg', $document['name_decompounded']);
    }

    /**
     * @param string|string[]|false $optionText
     * @dataProvider skipAttributeProvider
     */
    #[DataProvider('skipAttributeProvider')]
    public function test_builder_passes_skip_attribute_value_of_the_product(
        string $frontendInput,
        string|array|false $optionText,
        ?string $rawValue,
        string $expected,
    ): void {
        $product = $this->createMock(Product::class);
        $product->method('getName')->willReturn('Schuhregal Blackpool');
        $product->method('getTypeId')->willReturn('simple');
        $this->stubEmptyProductData($product, ['product_line' => $rawValue]);
        $attribute = $this->createStub(AbstractAttribute::class);
        $attribute->method('getFrontendInput')->willReturn($frontendInput);
        $resource = $this->createMock(ProductResource::class);
        $resource->method('getAttribute')->with('product_line')->willReturn($attribute);
        $product->method('getResource')->willReturn($resource);
        $product->method('getAttributeText')->with('product_line')->willReturn($optionText);
        $this->config->method('isGermanDecompoundingEnabled')->willReturn(true);
        $this->config->method('getDecompoundSkipAttribute')->willReturn('product_line');
        $this->nameDecompounder = $this->createMock(NameDecompounder::class);
        $this->nameDecompounder->expects(self::once())->method('decompound')
            ->with('Schuhregal Blackpool', $expected, 3)
            ->willReturn('Schuhregal Regal Blackpool');

        $this->buildSut()->build($product, 3);
    }

    /** @return array<string, array{string, string|string[]|false, ?string, string}> */
    public static function skipAttributeProvider(): array
    {
        return [
            'select uses the option label' => ['select', 'Blackpool', '42', 'Blackpool'],
            'multiselect joins the option labels' => [
                'multiselect',
                ['Blackpool', 'Lausanne'],
                '42,43',
                'Blackpool Lausanne',
            ],
            'select without a value' => ['select', false, null, ''],
            'text uses the raw value' => ['text', false, 'Blackpool', 'Blackpool'],
            'text without a value' => ['text', false, null, ''],
        ];
    }

    public function test_builder_passes_empty_skip_words_when_attribute_does_not_exist(): void
    {
        $product = $this->createProduct(name: 'Schuhregal');
        $this->stubEmptyProductData($product);
        $resource = $this->createStub(ProductResource::class);
        $resource->method('getAttribute')->willReturn(false);
        $product->method('getResource')->willReturn($resource);
        $this->config->method('isGermanDecompoundingEnabled')->willReturn(true);
        $this->config->method('getDecompoundSkipAttribute')->willReturn('removed_attribute');
        $this->nameDecompounder = $this->createMock(NameDecompounder::class);
        $this->nameDecompounder->expects(self::once())->method('decompound')
            ->with('Schuhregal', '', 3)
            ->willReturn('Schuhregal Regal');

        $this->buildSut()->build($product, 3);
    }

    public function test_simple_document_has_final_and_regular_price_and_no_children(): void
    {
        $product = $this->createProduct();
        $this->stubNonPriceData($product);
        $this->priceCalculator = $this->createMock(PriceCalculatorInterface::class);
        $this->priceCalculator->method('getFinalPrice')->with($product)->willReturn(17.9);
        $this->priceCalculator->method('getRegularPrice')->with($product)->willReturn(19.9);
        $this->salableResolver = $this->createMock(SalableResolverInterface::class);
        $this->salableResolver->method('isSalable')->with($product, 1)->willReturn(true);

        $document = $this->buildSut()->build($product, 1);

        self::assertNotNull($document);
        self::assertSame(17.9, $document['final_price']);
        self::assertSame(17.9, $document['price']);
        self::assertSame(19.9, $document['regular_price']);
        self::assertTrue($document['in_stock']);
        self::assertArrayNotHasKey('children', $document);
        self::assertArrayNotHasKey('special_price', $document);
    }

    public function test_grouped_document_has_children_in_position_order_with_prices_and_stock(): void
    {
        $parent = $this->createGroupedProduct([[39.9, 44.9, true, 1.0], [21.5, 21.5, false, 6.0]]);

        $document = $this->buildSut()->build($parent, 1);

        self::assertNotNull($document);
        self::assertSame(
            [
                [
                    'id' => 100,
                    'sku' => 'CHILD-0',
                    'name' => 'Child 0',
                    'final_price' => 39.9,
                    'regular_price' => 44.9,
                    'in_stock' => true,
                    'qty_increment' => 1.0,
                ],
                [
                    'id' => 101,
                    'sku' => 'CHILD-1',
                    'name' => 'Child 1',
                    'final_price' => 21.5,
                    'regular_price' => 21.5,
                    'in_stock' => false,
                    'qty_increment' => 6.0,
                ],
            ],
            $document['children'],
        );
    }

    public function test_grouped_parent_is_in_stock_when_any_child_is_salable(): void
    {
        $parent = $this->createGroupedProduct([[10.0, 12.0, false], [25.0, 29.0, true], [30.0, 30.0, false]]);

        $document = $this->buildSut()->build($parent, 1);

        self::assertNotNull($document);
        self::assertTrue($document['in_stock']);
        self::assertSame(25.0, $document['final_price']);
        self::assertSame(25.0, $document['price']);
        self::assertSame(29.0, $document['regular_price']);
    }

    public function test_grouped_parent_with_all_children_out_of_stock_is_out_of_stock_with_min_price_of_all_children(): void
    {
        $parent = $this->createGroupedProduct([[30.0, 35.0, false], [20.0, 24.0, false]]);

        $document = $this->buildSut()->build($parent, 1);

        self::assertNotNull($document);
        self::assertFalse($document['in_stock']);
        self::assertSame(20.0, $document['final_price']);
        self::assertSame(20.0, $document['price']);
        self::assertSame(24.0, $document['regular_price']);
    }

    public function test_grouped_parent_without_enabled_children_is_not_indexed(): void
    {
        $parent = $this->createGroupedProduct([]);

        self::assertNull($this->buildSut()->build($parent, 1));
    }

    public function test_build_skips_unsalable_product_when_excluding_out_of_stock(): void
    {
        $product = $this->createUnsalableProduct();
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('isExcludeOutOfStock')->with(1)->willReturn(true);

        self::assertNull($this->buildSut()->build($product, 1));
    }

    public function test_build_keeps_unsalable_product_when_not_excluding(): void
    {
        $product = $this->createUnsalableProduct();
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('isExcludeOutOfStock')->with(1)->willReturn(false);

        $document = $this->buildSut()->build($product, 1);

        self::assertNotNull($document);
        self::assertFalse($document['in_stock']);
    }

    public function test_build_skips_grouped_parent_without_salable_children_when_excluding(): void
    {
        $parent = $this->createGroupedProduct([[30.0, 35.0, false], [20.0, 24.0, false]]);
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('isExcludeOutOfStock')->with(1)->willReturn(true);

        self::assertNull($this->buildSut()->build($parent, 1));
    }

    public function test_composite_parent_holds_the_distinct_attribute_values_of_itself_and_its_children(): void
    {
        $parent = $this->createProduct(id: 10, sku: 'JT', name: 'Jagertee', typeId: 'configurable');
        $parent->method('isComposite')->willReturn(true);
        $parent->method('getData')->willReturn(null);
        $this->priceCalculator->method('getFinalPrice')->willReturn(9.9);
        $this->categoryResolver->method('getCategoryData')->willReturn([
            'categories' => [], 'category_ids' => [],
            'categories.lvl0' => [], 'categories.lvl1' => [], 'categories.lvl2' => [],
        ]);
        $this->attributeResolver = $this->createMock(AttributeResolverInterface::class);
        $this->attributeResolver->method('getExtraAttributes')->with($parent)->willReturn([
            'trade_name' => ['Jagertee'],
            'color' => ['Braun'],
        ]);
        $this->compositeChildrenResolver = $this->createMock(CompositeChildrenDataResolver::class);
        $this->compositeChildrenResolver->method('getChildren')->with(10, 1)->willReturn([
            ['name' => 'Jagertee 0,02l', 'sku' => 'JT-002', 'attributes' => ['trade_name' => ['Likör'], 'volume_percent' => ['40']]],
            ['name' => 'Jagertee 0,5l', 'sku' => 'JT-05', 'attributes' => ['trade_name' => ['Jagertee'], 'volume_percent' => ['40']]],
        ]);

        $document = $this->buildSut()->build($parent, 1);

        self::assertNotNull($document);
        self::assertSame(['Jagertee', 'Likör'], $document['trade_name']);
        self::assertSame(['Braun'], $document['color']);
        self::assertSame(['40'], $document['volume_percent']);
        self::assertSame(['Jagertee 0,02l', 'Jagertee 0,5l', 'JT-002', 'JT-05'], $document['children_text']);
        self::assertSame(9.9, $document['price']);
    }

    public function test_sort_fields_are_built_from_the_own_and_the_merged_attribute_values(): void
    {
        $parent = $this->createProduct(id: 10, sku: 'JT', name: 'Jagertee', typeId: 'configurable');
        $parent->method('isComposite')->willReturn(true);
        $this->attributeResolver->method('getExtraAttributes')->willReturn(['trade_name' => ['Jagertee']]);
        $this->stubEmptyProductData($parent);
        $this->compositeChildrenResolver->method('getChildren')->willReturn([
            ['name' => 'Jagertee 0,02l', 'sku' => 'JT-002', 'attributes' => ['volume_percent' => ['40.0 %']]],
        ]);
        $this->sortableAttributes = $this->createMock(SortableAttributeProvider::class);
        $this->sortableAttributes->expects(self::once())
            ->method('buildSortFields')
            ->with(['trade_name' => ['Jagertee']], ['trade_name' => ['Jagertee'], 'volume_percent' => ['40.0 %']], 1)
            ->willReturn(['volume_percent_sort' => 40.0]);

        $document = $this->buildSut()->build($parent, 1);

        self::assertNotNull($document);
        self::assertSame(40.0, $document['volume_percent_sort']);
    }

    public function test_child_values_never_overwrite_core_document_fields(): void
    {
        $parent = $this->createProduct(id: 10, typeId: 'bundle');
        $parent->method('isComposite')->willReturn(true);
        $this->stubEmptyProductData($parent);
        $this->compositeChildrenResolver->method('getChildren')->willReturn([
            ['name' => 'Child', 'sku' => 'C', 'attributes' => ['price' => ['1.00']]],
        ]);

        $document = $this->buildSut()->build($parent, 1);

        self::assertNotNull($document);
        self::assertSame(0.0, $document['price']);
    }

    public function test_product_that_is_not_composite_resolves_no_children(): void
    {
        $product = $this->createProduct();
        $this->stubEmptyProductData($product);
        $this->compositeChildrenResolver = $this->createMock(CompositeChildrenDataResolver::class);
        $this->compositeChildrenResolver->expects(self::never())->method('getChildren');

        $document = $this->buildSut()->build($product, 1);

        self::assertNotNull($document);
        self::assertArrayNotHasKey('children_text', $document);
    }

    public function test_composite_parent_without_children_gets_no_children_text(): void
    {
        $parent = $this->createProduct(id: 10, typeId: 'configurable');
        $parent->method('isComposite')->willReturn(true);
        $this->stubEmptyProductData($parent);
        $this->compositeChildrenResolver->method('getChildren')->willReturn([]);

        self::assertArrayNotHasKey('children_text', $this->buildSut()->build($parent, 1) ?? []);
    }

    public function test_grouped_parent_keeps_its_display_children_next_to_the_children_text(): void
    {
        $parent = $this->createGroupedProduct([[39.9, 44.9, true], [21.5, 21.5, true]]);
        $parent->method('isComposite')->willReturn(true);
        $this->compositeChildrenResolver = $this->createMock(CompositeChildrenDataResolver::class);
        $this->compositeChildrenResolver->method('getChildren')->with(10, 1)->willReturn([
            ['name' => 'Child 0', 'sku' => 'CHILD-0', 'attributes' => []],
            ['name' => 'Child 1', 'sku' => 'CHILD-1', 'attributes' => []],
        ]);

        $document = $this->buildSut()->build($parent, 1);

        self::assertNotNull($document);
        self::assertSame(['CHILD-0', 'CHILD-1'], array_column($document['children'], 'sku'));
        self::assertSame(['Child 0', 'Child 1', 'CHILD-0', 'CHILD-1'], $document['children_text']);
        self::assertSame(21.5, $document['price']);
    }

    public function test_preload_children_resolves_the_composite_products_of_the_batch(): void
    {
        $simple = $this->createProduct(id: 1);
        $grouped = $this->createProduct(id: 2, typeId: Grouped::TYPE_CODE);
        $grouped->method('isComposite')->willReturn(true);
        $configurable = $this->createProduct(id: 3, typeId: 'configurable');
        $configurable->method('isComposite')->willReturn(true);
        $collection = $this->createStub(ProductCollection::class);
        $collection->method('getItems')->willReturn([1 => $simple, 2 => $grouped, 3 => $configurable]);

        $this->compositeChildrenResolver = $this->createMock(CompositeChildrenDataResolver::class);
        $this->compositeChildrenResolver->expects(self::once())->method('preload')->with([2, 3], 4);

        $this->buildSut()->preloadChildren($collection, 4);
    }

    public function test_build_holds_the_cross_sell_ids_of_the_product(): void
    {
        $product = $this->createProduct(id: 7);
        $this->stubEmptyProductData($product);
        $this->crossSellResolver = $this->createMock(CrossSellResolver::class);
        $this->crossSellResolver->method('getCrossSellIds')->with(7)->willReturn([12, 9]);

        $document = $this->buildSut()->build($product, 1);

        self::assertNotNull($document);
        self::assertSame([12, 9], $document['crosssell_ids']);
    }

    public function test_preload_cross_sells_resolves_every_product_of_the_batch(): void
    {
        $collection = $this->createStub(ProductCollection::class);
        $collection->method('getItems')->willReturn([
            1 => $this->createProduct(id: 1),
            2 => $this->createProduct(id: 2),
            3 => $this->createProduct(id: 3),
        ]);

        $this->crossSellResolver = $this->createMock(CrossSellResolver::class);
        $this->crossSellResolver->expects(self::once())->method('preload')->with([1, 2, 3]);

        $this->buildSut()->preloadCrossSells($collection);
    }

    public function test_build_holds_the_sales_count_of_the_store(): void
    {
        $product = $this->createProduct(id: 7);
        $this->stubEmptyProductData($product);
        $this->salesCountResolver = $this->createMock(SalesCountResolverInterface::class);
        $this->salesCountResolver->method('getSalesCount')->with(7, 3)->willReturn(11);

        $document = $this->buildSut()->build($product, 3);

        self::assertNotNull($document);
        self::assertSame(11, $document['sales_count']);
    }

    public function test_preload_sales_counts_resolves_every_product_of_the_batch(): void
    {
        $collection = $this->createStub(ProductCollection::class);
        $collection->method('getItems')->willReturn([
            1 => $this->createProduct(id: 1),
            2 => $this->createProduct(id: 2),
        ]);
        $this->salesCountResolver = $this->createMock(SalesCountResolverInterface::class);
        $this->salesCountResolver->expects(self::once())->method('preload')->with([1, 2], 3);

        $this->buildSut()->preloadSalesCounts($collection, 3);
    }

    /**
     * @param list<array{0: float, 1: float, 2: bool, 3?: float}> $children final price, regular price, salable,
     *     qty increment, in link position order
     */
    private function createGroupedProduct(array $children): Product&Stub
    {
        $associatedProducts = [];
        $finalPrices = [];
        $regularPrices = [];
        $salable = [];
        $qtyIncrements = [];
        foreach ($children as $index => $child) {
            $product = $this->createProduct(id: 100 + $index, sku: 'CHILD-' . $index, name: 'Child ' . $index);
            $associatedProducts[] = $product;
            $finalPrices[] = [$product, $child[0]];
            $regularPrices[] = [$product, $child[1]];
            $salable[] = [$product, 1, $child[2]];
            $qtyIncrements[] = [$product, 1, $child[3] ?? 1.0];
        }
        $this->priceCalculator->method('getFinalPrice')->willReturnMap($finalPrices);
        $this->priceCalculator->method('getRegularPrice')->willReturnMap($regularPrices);
        $this->salableResolver->method('isSalable')->willReturnMap($salable);
        $this->salableResolver->method('getQtyIncrement')->willReturnMap($qtyIncrements);

        $typeInstance = $this->createStub(Grouped::class);
        $typeInstance->method('getAssociatedProducts')->willReturn($associatedProducts);
        $parent = $this->createProduct(id: 10, typeId: Grouped::TYPE_CODE);
        $parent->method('getTypeInstance')->willReturn($typeInstance);
        $this->stubNonPriceData($parent);

        return $parent;
    }

    private function createUnsalableProduct(): Product&Stub
    {
        $product = $this->createProduct();
        $this->priceCalculator->method('getFinalPrice')->willReturn(0.0);
        $this->salableResolver->method('isSalable')->willReturn(false);
        $this->stubNonPriceData($product);

        return $product;
    }

    /** @param array<string, mixed> $data */
    private function stubEmptyProductData(Product&Stub $product, array $data = []): void
    {
        $this->priceCalculator->method('getFinalPrice')->willReturn(0.0);
        $this->salableResolver->method('isSalable')->willReturn(true);
        $this->stubNonPriceData($product, $data);
    }

    /** @param array<string, mixed> $data */
    private function stubNonPriceData(Product&Stub $product, array $data = []): void
    {
        $this->imageResolver->method('getImageUrl')->willReturn('');
        $this->urlResolver->method('getProductUrl')->willReturn('');
        $this->categoryResolver->method('getCategoryData')->willReturn([
            'categories' => [], 'category_ids' => [],
            'categories.lvl0' => [], 'categories.lvl1' => [], 'categories.lvl2' => [],
        ]);
        $this->attributeResolver->method('getExtraAttributes')->willReturn([]);
        $product->method('getData')->willReturnCallback(static fn (string $key): mixed => $data[$key] ?? null);
    }

    /**
     * @return Product&Stub
     */
    private function createProduct(
        int $id = 1,
        string $sku = 'SKU-001',
        string $name = 'Product Name',
        string $typeId = 'simple',
        int $visibility = 4,
        string $createdAt = '2024-01-01 00:00:00',
        string $updatedAt = '2024-01-01 00:00:00',
    ): Product&Stub {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getSku')->willReturn($sku);
        $product->method('getName')->willReturn($name);
        $product->method('getTypeId')->willReturn($typeId);
        $product->method('getVisibility')->willReturn($visibility);
        $product->method('getCreatedAt')->willReturn($createdAt);
        $product->method('getUpdatedAt')->willReturn($updatedAt);

        return $product;
    }
}
