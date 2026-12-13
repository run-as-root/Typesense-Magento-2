<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface;
use Magento\GroupedProduct\Model\Product\Type\Grouped;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\Decompound\NameDecompounder;
use RunAsRoot\TypeSense\Model\Indexer\Product\Recommended\RecommendedScoreCalculator;
use RunAsRoot\TypeSense\Model\Indexer\Product\Resolver\CompositeChildrenDataResolver;
use RunAsRoot\TypeSense\Model\Indexer\Product\Resolver\CrossSellResolver;
use RunAsRoot\TypeSense\Model\Indexer\Product\Resolver\GroupedChildrenResolver;
use RunAsRoot\TypeSense\Model\Indexer\Product\Resolver\SalableResolverInterface;

class ProductDataBuilder
{
    public const string EVENT_CATEGORY_DATA = 'run_as_root_typesense_product_category_data';
    public const string EVENT_COLLECTION_LOAD_BEFORE = 'run_as_root_typesense_product_collection_load_before';
    public const string EVENT_DOCUMENT_BUILD_AFTER = 'run_as_root_typesense_product_document_build_after';

    private const array CATEGORY_DATA_KEYS = [
        'categories',
        'category_ids',
        'categories.lvl0',
        'categories.lvl1',
        'categories.lvl2',
    ];

    public function __construct(
        private readonly AttributeResolverInterface $attributeResolver,
        private readonly PriceCalculatorInterface $priceCalculator,
        private readonly ImageResolverInterface $imageResolver,
        private readonly SalableResolverInterface $salableResolver,
        private readonly CategoryResolverInterface $categoryResolver,
        private readonly UrlResolverInterface $urlResolver,
        private readonly ProductCollectionFactory $collectionFactory,
        private readonly SalesCountResolverInterface $salesCountResolver,
        private readonly ReviewResolverInterface $reviewResolver,
        private readonly StoreManagerInterface $storeManager,
        private readonly TypeSenseConfigInterface $config,
        private readonly NameDecompounder $nameDecompounder,
        private readonly GroupedChildrenResolver $groupedChildrenResolver,
        private readonly NewProductResolverInterface $newProductResolver,
        private readonly CompositeChildrenDataResolver $compositeChildrenResolver,
        private readonly CrossSellResolver $crossSellResolver,
        private readonly SortableAttributeProvider $sortableAttributes,
        private readonly ManagerInterface $eventManager,
        private readonly LoggerInterface $logger,
        private readonly RecommendedScoreCalculator $recommendedScoreCalculator,
    ) {
    }

    /**
     * Resolves the children of the batch's composite products at once, so build() does not query them per parent.
     */
    public function preloadChildren(ProductCollection $collection, int $storeId): void
    {
        $parentIds = [];
        /** @var Product[] $products */
        $products = $collection->getItems();
        foreach ($products as $product) {
            if ($product->isComposite()) {
                $parentIds[] = (int) $product->getId();
            }
        }

        $this->compositeChildrenResolver->preload($parentIds, $storeId);
    }

    /**
     * Resolves the cross-sells of the whole batch at once, so build() does not query them per product.
     */
    public function preloadCrossSells(ProductCollection $collection): void
    {
        $productIds = [];
        /** @var Product[] $products */
        $products = $collection->getItems();
        foreach ($products as $product) {
            $productIds[] = (int) $product->getId();
        }

        $this->crossSellResolver->preload($productIds);
    }

    /**
     * Resolves the sales counts of the whole batch at once, so build() does not query them per product.
     */
    public function preloadSalesCounts(ProductCollection $collection, int $storeId): void
    {
        $productIds = [];
        /** @var Product[] $products */
        $products = $collection->getItems();
        foreach ($products as $product) {
            $productIds[] = (int) $product->getId();
        }

        $this->salesCountResolver->preload($productIds, $storeId);
    }

    /** @param int[] $productIds */
    public function preloadReviews(array $productIds, int $storeId): void
    {
        if ($this->reviewResolver instanceof ReviewBatchLoaderInterface) {
            $this->reviewResolver->preload($productIds, $storeId);
        }
    }

    /**
     * Build a Typesense document array from a product, or null when the product must not be indexed.
     *
     * @return array<string, mixed>|null
     */
    public function build(Product $product, int $storeId): ?array
    {
        $listingData = $this->getListingData($product, $storeId);
        if ($listingData === null) {
            return null;
        }

        if ($listingData['in_stock'] === false && $this->config->isExcludeOutOfStock($storeId)) {
            return null;
        }

        $productId = (int) $product->getId();
        $categoryData = $this->getCategoryData($product, $storeId);

        $document = [
            'id' => (string) $productId,
            'product_id' => $productId,
            'name' => (string) $product->getName(),
            'sku' => (string) $product->getSku(),
            'url' => $this->urlResolver->getProductUrl($product),
            'image_url' => $this->imageResolver->getImageUrl($product),
            'price' => $listingData['final_price'],
            'final_price' => $listingData['final_price'],
            'regular_price' => $listingData['regular_price'],
            'categories' => $categoryData['categories'],
            'category_ids' => $categoryData['category_ids'],
            'categories.lvl0' => $categoryData['categories.lvl0'],
            'categories.lvl1' => $categoryData['categories.lvl1'],
            'categories.lvl2' => $categoryData['categories.lvl2'],
            'categories_text' => implode(', ', $categoryData['categories']),
            'in_stock' => $listingData['in_stock'],
            'is_new' => $this->newProductResolver->isNew($product, $storeId),
            'type_id' => (string) $product->getTypeId(),
            'visibility' => (int) $product->getVisibility(),
            'created_at' => $this->toTimestamp((string) $product->getCreatedAt()),
            'updated_at' => $this->toTimestamp((string) $product->getUpdatedAt()),
        ];

        if (isset($listingData['children'])) {
            $document['children'] = $listingData['children'];
        }

        $description = $product->getData('description');
        if ($description !== null && $description !== '') {
            $document['description'] = strip_tags((string) $description);
        }

        $shortDescription = $product->getData('short_description');
        if ($shortDescription !== null && $shortDescription !== '') {
            $document['short_description'] = strip_tags((string) $shortDescription);
        }

        $document['sales_count'] = $this->salesCountResolver->getSalesCount($productId, $storeId);
        $document['rating_summary'] = $this->reviewResolver->getRatingSummary($productId, $storeId);
        $document['review_count'] = $this->reviewResolver->getReviewCount($productId, $storeId);
        $document['crosssell_ids'] = $this->crossSellResolver->getCrossSellIds($productId);

        $ownAttributes = $this->attributeResolver->getExtraAttributes($product);
        $attributes = $ownAttributes;
        if ($product->isComposite()) {
            $children = $this->compositeChildrenResolver->getChildren($productId, $storeId);
            $attributes = $this->mergeChildAttributes($attributes, $children);
            $childrenText = $this->getChildrenText($children);
            if ($childrenText !== []) {
                $document['children_text'] = $childrenText;
            }
        }

        $document += $this->sortableAttributes->buildSortFields($ownAttributes, $attributes, $storeId);

        $document += $attributes;

        $recommendedScore = $this->recommendedScoreCalculator->calculate($product, $document, $storeId);
        if ($recommendedScore !== null) {
            $document['recommended_score'] = $recommendedScore;
        }

        $transport = new DataObject(['document' => $document]);
        $this->eventManager->dispatch(
            self::EVENT_DOCUMENT_BUILD_AFTER,
            ['product' => $product, 'store_id' => $storeId, 'transport' => $transport],
        );
        $changedDocument = $transport->getData('document');
        if (!is_array($changedDocument)) {
            $this->logger->warning(sprintf(
                'Typesense document of product %d set by an observer must be an array, got %s; it was ignored.',
                $productId,
                get_debug_type($changedDocument),
            ));
            $changedDocument = $document;
        }
        $document = ['id' => (string) $productId] + $changedDocument;

        // An observer may have removed or replaced the name; without a usable one there is nothing to decompound.
        $name = $document['name'] ?? null;
        if (is_string($name) && $name !== '' && $this->config->isGermanDecompoundingEnabled($storeId)) {
            $document[NameDecompounder::FIELD] = $this->nameDecompounder->decompound(
                $name,
                $this->getSkipWordsSource($product, $storeId),
                $storeId,
            );
        }

        return $document;
    }

    /**
     * The category data of the product after observers changed it, or the resolver's data when an observer left
     * it without one of the category keys as an array.
     *
     * @return array<string, mixed>
     */
    private function getCategoryData(Product $product, int $storeId): array
    {
        $categoryData = $this->categoryResolver->getCategoryData($product);
        $transport = new DataObject(['category_data' => $categoryData]);
        $this->eventManager->dispatch(
            self::EVENT_CATEGORY_DATA,
            ['product' => $product, 'store_id' => $storeId, 'transport' => $transport],
        );

        $changedData = $transport->getData('category_data');
        if ($this->hasCategoryKeys($changedData)) {
            return $changedData;
        }

        $this->logger->warning(sprintf(
            'Typesense category data of product %d changed by an observer lacks one of %s as an array; it was ignored.',
            (int) $product->getId(),
            implode(', ', self::CATEGORY_DATA_KEYS),
        ));

        return $categoryData;
    }

    private function hasCategoryKeys(mixed $categoryData): bool
    {
        if (!is_array($categoryData)) {
            return false;
        }

        foreach (self::CATEGORY_DATA_KEYS as $key) {
            if (!is_array($categoryData[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Load a product collection filtered by entity IDs, scoped to a store.
     *
     * @param int[] $entityIds
     */
    public function getProductCollection(array $entityIds, int $storeId): ProductCollection
    {
        $collection = $this->collectionFactory->create();
        $collection->setStoreId($storeId);
        $collection->addAttributeToSelect('*');
        $collection->addUrlRewrite();
        $collection->addAttributeToFilter('status', ['eq' => Status::STATUS_ENABLED]);
        $collection->addWebsiteFilter((int) $this->storeManager->getStore($storeId)->getWebsiteId());
        // Catalog-only products are indexed too so category listings can show them; search filters them out.
        // Not setVisibility(): on a store collection it joins catalog_category_product_index, so a stale
        // category index decides what gets indexed and products in no category are dropped.
        $collection->addAttributeToFilter('visibility', ['in' => [
            Visibility::VISIBILITY_IN_CATALOG,
            Visibility::VISIBILITY_IN_SEARCH,
            Visibility::VISIBILITY_BOTH,
        ]]);

        if ($entityIds !== []) {
            $collection->addFieldToFilter('entity_id', ['in' => $entityIds]);
        }

        $this->eventManager->dispatch(
            self::EVENT_COLLECTION_LOAD_BEFORE,
            ['collection' => $collection, 'store_id' => $storeId, 'entity_ids' => $entityIds],
        );

        return $collection;
    }

    /**
     * @return array{final_price: float, regular_price: float, in_stock: bool, children?: list<array<string, mixed>>}|null
     */
    private function getListingData(Product $product, int $storeId): ?array
    {
        if ($product->getTypeId() !== Grouped::TYPE_CODE) {
            return [
                'final_price' => $this->priceCalculator->getFinalPrice($product),
                'regular_price' => $this->priceCalculator->getRegularPrice($product),
                'in_stock' => $this->salableResolver->isSalable($product, $storeId),
            ];
        }

        $children = $this->groupedChildrenResolver->getChildren($product, $storeId);
        if ($children === []) {
            return null;
        }

        $salableChildren = array_filter($children, static fn (array $child): bool => $child['in_stock']);
        // The "from" price is the cheapest buyable size; only when nothing is buyable does any size count,
        // so an out-of-stock tile still shows a real price instead of 0.
        $cheapest = $this->getCheapestChild($salableChildren !== [] ? $salableChildren : $children);

        return [
            'final_price' => $cheapest['final_price'],
            'regular_price' => $cheapest['regular_price'],
            'in_stock' => $salableChildren !== [],
            'children' => $children,
        ];
    }

    /**
     * @param non-empty-array<array{final_price: float, regular_price: float}> $children
     * @return array{final_price: float, regular_price: float}
     */
    private function getCheapestChild(array $children): array
    {
        $cheapest = reset($children);
        foreach ($children as $child) {
            if ($child['final_price'] < $cheapest['final_price']) {
                $cheapest = $child;
            }
        }

        return $cheapest;
    }

    /**
     * @param array<string, list<string>> $attributes
     * @param list<array{name: string, sku: string, attributes: array<string, list<string>>}> $children
     * @return array<string, list<string>>
     */
    private function mergeChildAttributes(array $attributes, array $children): array
    {
        foreach ($children as $child) {
            foreach ($child['attributes'] as $code => $values) {
                $attributes[$code] = array_values(array_unique([...($attributes[$code] ?? []), ...$values]));
            }
        }

        return $attributes;
    }

    /**
     * @param list<array{name: string, sku: string, attributes: array<string, list<string>>}> $children
     * @return list<string>
     */
    private function getChildrenText(array $children): array
    {
        $texts = [...array_column($children, 'name'), ...array_column($children, 'sku')];

        return array_values(array_unique(array_filter($texts, static fn (string $text): bool => $text !== '')));
    }

    private function getSkipWordsSource(Product $product, int $storeId): string
    {
        $code = $this->config->getDecompoundSkipAttribute($storeId);
        if ($code === '') {
            return '';
        }

        $attribute = $product->getResource()->getAttribute($code);
        if (!$attribute) {
            return '';
        }

        if (in_array($attribute->getFrontendInput(), ['select', 'multiselect'], true)) {
            $text = $product->getAttributeText($code);

            return is_array($text) ? implode(' ', $text) : (string) $text;
        }

        return (string) $product->getData($code);
    }

    private function toTimestamp(string $dateString): int
    {
        if ($dateString === '') {
            return 0;
        }

        $ts = strtotime($dateString);

        return $ts !== false ? $ts : 0;
    }
}
