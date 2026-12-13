<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

use Magento\Framework\App\ResourceConnection;

class ReviewResolver implements ReviewBatchLoaderInterface
{
    private ?int $storeId = null;

    /** @var array<int, array{rating_summary: int, reviews_count: int}|null> */
    private array $summaries = [];

    public function __construct(private readonly ResourceConnection $resourceConnection)
    {
    }

    public function getRatingSummary(int $productId, int $storeId): int
    {
        $this->ensureLoaded($productId, $storeId);
        return $this->summaries[$productId]['rating_summary'] ?? 0;
    }

    public function getReviewCount(int $productId, int $storeId): int
    {
        $this->ensureLoaded($productId, $storeId);
        return $this->summaries[$productId]['reviews_count'] ?? 0;
    }

    private function ensureLoaded(int $productId, int $storeId): void
    {
        if ($this->storeId !== $storeId || !array_key_exists($productId, $this->summaries)) {
            $this->preload([$productId], $storeId);
        }
    }

    public function preload(array $productIds, int $storeId): void
    {
        $this->storeId = $storeId;
        $this->summaries = array_fill_keys($productIds, null);
        if (!$productIds) {
            return;
        }

        $connection = $this->resourceConnection->getConnection();
        $tableName = $this->resourceConnection->getTableName('review_entity_summary');
        if (!$connection->isTableExists($tableName)) {
            return;
        }

        $select = $connection->select()
            ->from($tableName, ['entity_pk_value', 'rating_summary', 'reviews_count'])
            ->where('store_id = ?', $storeId)
            ->where('entity_type = ?', 1)
            ->where('entity_pk_value IN (?)', $productIds);

        foreach ($connection->fetchAll($select) as $row) {
            $this->summaries[(int) $row['entity_pk_value']] = [
                'rating_summary' => (int) $row['rating_summary'],
                'reviews_count' => (int) $row['reviews_count'],
            ];
        }
    }
}
