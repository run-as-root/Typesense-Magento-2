<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer;

use Magento\Framework\App\ResourceConnection;

/**
 * Entities whose update arrived while their store view was rebuilt. The rebuild replaces the live collection, so
 * the update is noted here and written after the swap instead of into the collection that is leaving.
 *
 * Every note is a row of its own with a rising ID. A reader works up to the last ID it saw, so an entity that is
 * noted again while it is being written keeps its newer row.
 */
class PendingUpdates
{
    private const TABLE = 'run_as_root_typesense_pending_update';

    private const INSERT_CHUNK_SIZE = 1000;

    public function __construct(
        private readonly ResourceConnection $resource,
    ) {
    }

    /**
     * @param int[] $entityIds
     */
    public function add(string $entityType, int $storeId, array $entityIds): void
    {
        foreach (array_chunk($entityIds, self::INSERT_CHUNK_SIZE) as $chunk) {
            $rows = [];
            foreach ($chunk as $entityId) {
                $rows[] = ['entity_type' => $entityType, 'store_id' => $storeId, 'entity_id' => (int) $entityId];
            }
            $this->resource->getConnection()->insertMultiple($this->resource->getTableName(self::TABLE), $rows);
        }
    }

    /**
     * The newest note of the store view, or 0 when nothing is noted.
     */
    public function lastId(string $entityType, int $storeId): int
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE), ['MAX(pending_id)'])
            ->where('store_id = ?', $storeId)
            ->where('entity_type = ?', $entityType);

        return (int) $connection->fetchOne($select);
    }

    /**
     * @return int[] Up to $size entities that were noted up to $lastId
     */
    public function getBatch(string $entityType, int $storeId, int $lastId, int $size): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->distinct()
            ->from($this->resource->getTableName(self::TABLE), ['entity_id'])
            ->where('store_id = ?', $storeId)
            ->where('entity_type = ?', $entityType)
            ->where('pending_id <= ?', $lastId)
            ->order('entity_id ASC')
            ->limit($size);

        $entityIds = [];
        foreach ($connection->fetchCol($select) as $entityId) {
            $entityIds[] = (int) $entityId;
        }

        return $entityIds;
    }

    /**
     * Removes the notes of the given entities up to $lastId. Newer notes of the same entities stay.
     *
     * @param int[] $entityIds
     */
    public function remove(string $entityType, int $storeId, array $entityIds, int $lastId): void
    {
        if ($entityIds === []) {
            return;
        }

        $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            [
                'store_id = ?' => $storeId,
                'entity_type = ?' => $entityType,
                'entity_id IN (?)' => $entityIds,
                'pending_id <= ?' => $lastId,
            ],
        );
    }
}
