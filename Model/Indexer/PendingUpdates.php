<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer;

use Magento\Framework\App\ResourceConnection;

/**
 * Entities whose update arrived while their store view was rebuilt. The rebuild replaces the live collection, so
 * the update is kept here and applied after the swap instead of being written into the collection that is leaving.
 */
class PendingUpdates
{
    private const TABLE = 'run_as_root_typesense_pending_update';

    private const CHUNK_SIZE = 1000;

    public function __construct(
        private readonly ResourceConnection $resource,
    ) {
    }

    /**
     * @param int[] $entityIds
     */
    public function add(string $entityType, int $storeId, array $entityIds): void
    {
        // Concurrent writers that take the row locks in one order cannot deadlock each other.
        sort($entityIds);

        foreach (array_chunk($entityIds, self::CHUNK_SIZE) as $chunk) {
            $rows = [];
            foreach ($chunk as $entityId) {
                $rows[] = ['entity_type' => $entityType, 'store_id' => $storeId, 'entity_id' => (int) $entityId];
            }
            // An entity that is already waiting stays one row.
            $this->resource->getConnection()->insertOnDuplicate(
                $this->resource->getTableName(self::TABLE),
                $rows,
                ['entity_id'],
            );
        }
    }

    /**
     * @return int[]
     */
    public function get(string $entityType, int $storeId): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE), ['entity_id'])
            ->where('entity_type = ?', $entityType)
            ->where('store_id = ?', $storeId);

        $entityIds = [];
        foreach ($connection->fetchCol($select) as $entityId) {
            $entityIds[] = (int) $entityId;
        }

        return $entityIds;
    }

    /**
     * @param int[] $entityIds
     */
    public function remove(string $entityType, int $storeId, array $entityIds): void
    {
        foreach (array_chunk($entityIds, self::CHUNK_SIZE) as $chunk) {
            $this->resource->getConnection()->delete(
                $this->resource->getTableName(self::TABLE),
                ['entity_type = ?' => $entityType, 'store_id = ?' => $storeId, 'entity_id IN (?)' => $chunk],
            );
        }
    }
}
