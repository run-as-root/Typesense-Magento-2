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
     * Reindex one store view: fully, or only the given entities. A store that is not indexable is skipped.
     *
     * @param int[] $entityIds Empty = full reindex
     */
    public function reindexStore(string $entityType, int $storeId, array $entityIds = []): void;

    /**
     * Update the given entities in every store view that is not being fully rebuilt right now.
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
