<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Api;

interface IndexerOrchestratorInterface
{
    /**
     * Reindex a specific entity type, optionally for specific entity IDs.
     *
     * @param int[] $entityIds Empty = full reindex
     */
    public function reindex(string $entityType, array $entityIds = []): void;

    /**
     * Fully reindex one store view. A store that is not indexable is skipped.
     */
    public function reindexStore(string $entityType, int $storeId): void;

    /**
     * Update the given entities in one store view, waiting for a reindex of that store view to finish.
     * A store that is not indexable is skipped.
     *
     * @param int[] $entityIds
     * @throws \RunAsRoot\TypeSense\Model\Indexer\StoreRebuildingException when a full rebuild still held the store
     */
    public function reindexStoreEntities(string $entityType, int $storeId, array $entityIds): void;

    /**
     * Update the given entities in every store view that is free, without waiting for the others.
     *
     * @param int[] $entityIds
     * @return int[] IDs of the store views that were skipped and still need the update
     */
    public function reindexIdleStores(string $entityType, array $entityIds): array;

    /**
     * Reindex all registered entity types.
     */
    public function reindexAll(): void;
}
