<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Customer\Api\Data\GroupInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Api\CollectionSettingsProviderInterface;
use RunAsRoot\TypeSense\Api\EntityIndexerInterface;

class ProductEntityIndexer implements EntityIndexerInterface, CollectionSettingsProviderInterface
{
    public function __construct(
        private readonly ProductDataBuilder $dataBuilder,
        private readonly ProductSchemaProviderInterface $schemaProvider,
        private readonly CategoryPositionResolver $positionResolver,
        private readonly TypeSenseConfigInterface $config,
    ) {
    }

    public function getEntityType(): string
    {
        return 'product';
    }

    public function getIndexerCode(): string
    {
        return 'typesense_product';
    }

    public function getSchemaFields(): array
    {
        return [...$this->schemaProvider->getFields(), $this->positionResolver->getSchemaField()];
    }

    public function getCollectionSettings(): array
    {
        return $this->schemaProvider->getCollectionSettings();
    }

    public function buildDocuments(array $entityIds, int $storeId): iterable
    {
        $size = max(1, $this->config->getBatchSize($storeId));
        if ($entityIds !== []) {
            foreach (array_chunk($entityIds, $size) as $ids) {
                yield from $this->buildBatch($this->dataBuilder->getProductCollection($ids, $storeId), $storeId);
            }
            return;
        }

        // A fresh collection releases EAV values and children between batches. Seek past the last
        // primary key so concurrent deletions cannot shift an offset and skip the next product.
        $lastId = 0;
        do {
            $collection = $this->dataBuilder->getProductCollection([], $storeId);
            $collection->getSelect()->where('e.entity_id > ?', $lastId)->order('e.entity_id ASC');
            $collection->setPageSize($size);
            $ids = array_keys($collection->getItems());
            if ($ids === []) {
                return;
            }
            $lastId = (int) max($ids);
            yield from $this->buildBatch($collection, $storeId);
            $collection->clear();
        } while (count($ids) === $size);
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function buildBatch(Collection $collection, int $storeId): \Generator
    {
        // Magento's bulk helpers use already loaded items. Load only the current page first.
        $productIds = array_map('intval', array_keys($collection->getItems()));
        $collection->addCategoryIds();
        $collection->addTierPriceDataByGroupId(GroupInterface::NOT_LOGGED_IN_ID);
        $this->dataBuilder->preloadChildren($collection, $storeId);
        $this->dataBuilder->preloadCrossSells($collection);
        $this->dataBuilder->preloadSalesCounts($collection, $storeId);
        $this->dataBuilder->preloadReviews($productIds, $storeId);
        $positions = $this->positionResolver->load($productIds);

        /** @var Product $product */
        foreach ($collection as $product) {
            // Not yielding a product makes a partial reindex delete its stale document.
            $document = $this->dataBuilder->build($product, $storeId);
            if ($document !== null) {
                yield $document + $this->positionResolver->toFields(
                    $positions[(int) $product->getId()] ?? [],
                    $document['category_ids'] ?? [],
                );
            }
        }
    }

    public function getDocumentId(int $entityId): string
    {
        return (string) $entityId;
    }
}
