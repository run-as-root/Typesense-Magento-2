<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\App\Emulation;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\AliasManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionSettingsProviderInterface;
use RunAsRoot\TypeSense\Api\EntityIndexerInterface;
use RunAsRoot\TypeSense\Api\IndexerOrchestratorInterface;
use RunAsRoot\TypeSense\Api\SelfMaintainedEntityInterface;
use RunAsRoot\TypeSense\Model\Collection\ApplierFailedException;
use RunAsRoot\TypeSense\Model\Collection\CollectionNameResolver;
use RunAsRoot\TypeSense\Model\Collection\ZeroDowntimeService;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;

class IndexerOrchestrator implements IndexerOrchestratorInterface
{
    private const LOCK_TIMEOUT = 300;

    /** Seconds: enough for another partial update of the store view to finish. */
    private const IDLE_STORE_LOCK_TIMEOUT = 5;

    public function __construct(
        private readonly EntityIndexerPool $indexerPool,
        private readonly ZeroDowntimeService $zeroDowntimeService,
        private readonly BatchImportService $batchImportService,
        private readonly CollectionNameResolver $nameResolver,
        private readonly TypeSenseConfigInterface $config,
        private readonly IndexableStoreResolver $storeResolver,
        private readonly AliasManagerInterface $aliasManager,
        private readonly CollectionManagerInterface $collectionManager,
        private readonly DocumentDeleter $documentDeleter,
        private readonly LoggerInterface $logger,
        private readonly Emulation $emulation,
        private readonly SchemaChangeHandler $schemaChangeHandler,
        private readonly State $appState,
        private readonly LockManagerInterface $lockManager,
        private readonly Product\ImportHistory $importHistory,
    ) {
    }

    /**
     * Reindex a specific entity type, optionally for specific entity IDs.
     *
     * @param int[] $entityIds Empty = full reindex
     */
    public function reindex(string $entityType, array $entityIds = []): void
    {
        $indexer = $this->indexerPool->getIndexer($entityType);

        $changedSchemas = [];
        $applierFailures = [];
        $stores = $this->storeResolver->getStores($entityType);
        try {
            foreach ($stores as $store) {
                $storeId = (int) $store->getId();
                try {
                    $schemaChanged = $this->guardedStoreReindex($indexer, $entityType, $store->getCode(), $storeId, $entityIds);
                } catch (ApplierFailedException $e) {
                    // The store keeps its live collection, so the other stores can still be brought up to date.
                    $this->logger->error($e->getMessage(), ['exception' => $e]);
                    $applierFailures[] = $e;
                    continue;
                }
                if ($schemaChanged) {
                    $changedSchemas[] = $this->nameResolver->resolve($entityType, $store->getCode(), $storeId);
                }
            }
        } finally {
            // The stores reindexed before a failing one are live with their new schema.
            if ($entityIds === []) {
                $this->schemaChangeHandler->handle($changedSchemas);
            }
        }

        $this->throwApplierFailures($applierFailures);
    }

    /** @param int[] $ids */
    public function repairProducts(int $storeId, array $ids): void
    {
        if (!$ids) {
            throw new \InvalidArgumentException('A targeted repair requires product IDs.');
        }
        foreach ($this->storeResolver->getStores('product') as $store) {
            if ((int) $store->getId() === $storeId) {
                $this->guardedStoreReindex(
                    $this->indexerPool->getIndexer('product'),
                    'product',
                    $store->getCode(),
                    $storeId,
                    $ids,
                );
                return;
            }
        }
        throw new \RuntimeException('The store is no longer indexable.');
    }

    /**
     * Fully reindex one store view. A store that is not indexable is skipped.
     */
    public function reindexStore(string $entityType, int $storeId): void
    {
        $indexer = $this->indexerPool->getIndexer($entityType);
        $store = $this->findIndexableStore($entityType, $storeId);
        if ($store === null) {
            return;
        }

        $storeCode = $store->getCode();
        $changedSchemas = [];

        try {
            $schemaChanged = $this->guardedStoreReindex($indexer, $entityType, $storeCode, $storeId, []);
            if ($schemaChanged) {
                $changedSchemas[] = $this->nameResolver->resolve($entityType, $storeCode, $storeId);
            }
        } catch (ApplierFailedException $e) {
            // The store keeps its live collection.
            $this->logger->error($e->getMessage(), ['exception' => $e]);
            throw $e;
        } finally {
            $this->schemaChangeHandler->handle($changedSchemas);
        }
    }

    /**
     * Update the given entities in one store view, waiting for a reindex of that store view to finish.
     * A store that is not indexable is skipped.
     *
     * @param int[] $entityIds
     */
    public function reindexStoreEntities(string $entityType, int $storeId, array $entityIds): void
    {
        if (!$entityIds) {
            throw new \InvalidArgumentException('An update of one store requires entity IDs.');
        }

        $indexer = $this->indexerPool->getIndexer($entityType);
        $store = $this->findIndexableStore($entityType, $storeId);
        if ($store === null) {
            return;
        }

        $this->guardedStoreReindex($indexer, $entityType, $store->getCode(), $storeId, $entityIds);
    }

    /**
     * Update the given entities in every store view that is free, without waiting for the others. A full rebuild
     * holds a store for minutes, so the caller gets the skipped stores back instead of waiting for each of them.
     *
     * @param int[] $entityIds
     * @return int[] IDs of the store views that were skipped and still need the update
     */
    public function reindexIdleStores(string $entityType, array $entityIds): array
    {
        if (!$entityIds) {
            throw new \InvalidArgumentException('An update of the idle stores requires entity IDs.');
        }

        $indexer = $this->indexerPool->getIndexer($entityType);
        $busyStoreIds = [];

        foreach ($this->storeResolver->getStores($entityType) as $store) {
            $storeId = (int) $store->getId();
            $lockName = $this->lockName($entityType, $storeId);
            // The mark saves the wait for a rebuild that is known to run; the short timeout covers a rebuild
            // that is about to start and another update that takes long.
            if ($this->lockManager->isLocked($this->rebuildMarkName($entityType, $storeId))
                || !$this->lockManager->lock($lockName, self::IDLE_STORE_LOCK_TIMEOUT)
            ) {
                $busyStoreIds[] = $storeId;
                continue;
            }

            try {
                $this->runStoreReindex($indexer, $entityType, $store->getCode(), $storeId, $entityIds);
            } finally {
                $this->lockManager->unlock($lockName);
            }
        }

        return $busyStoreIds;
    }

    private function findIndexableStore(string $entityType, int $storeId): ?StoreInterface
    {
        foreach ($this->storeResolver->getStores($entityType) as $indexableStore) {
            if ((int) $indexableStore->getId() === $storeId) {
                return $indexableStore;
            }
        }

        $this->logger->info("Skipping {$entityType} for store ID {$storeId}: store is not indexable");

        return null;
    }

    /**
     * Reindex all registered entity types.
     */
    public function reindexAll(): void
    {
        $entityTypes = array_keys($this->indexerPool->getAll());

        $applierFailures = [];
        foreach ($entityTypes as $entityType) {
            try {
                $this->reindex($entityType);
            } catch (ApplierFailedException $e) {
                $applierFailures[] = $e;
            }
        }

        $this->throwApplierFailures($applierFailures);
    }

    /**
     * @param list<ApplierFailedException> $failures
     */
    private function throwApplierFailures(array $failures): void
    {
        if ($failures === []) {
            return;
        }

        if (count($failures) === 1) {
            throw $failures[0];
        }

        $messages = array_map(static fn (ApplierFailedException $e): string => $e->getMessage(), $failures);
        throw new ApplierFailedException(implode("\n", $messages), 0, $failures[0]);
    }

    /**
     * Partial writes must read their documents after a pending swap. A timeout is a retryable failure.
     * A full rebuild also marks the store, so an update of the idle stores can skip it without waiting.
     */
    private function guardedStoreReindex(
        EntityIndexerInterface $indexer,
        string $entityType,
        string $storeCode,
        int $storeId,
        array $entityIds,
    ): bool {
        $lockName = $this->lockName($entityType, $storeId);
        $rebuildMarkName = $this->rebuildMarkName($entityType, $storeId);
        if (!$this->lockManager->lock($lockName, self::LOCK_TIMEOUT)) {
            $message = "Timed out waiting to update {$entityType} for store {$storeCode}";
            if ($entityIds !== [] && $this->lockManager->isLocked($rebuildMarkName)) {
                throw new StoreRebuildingException($message);
            }

            throw new \RuntimeException($message);
        }

        try {
            if ($entityIds !== []) {
                return $this->runStoreReindex($indexer, $entityType, $storeCode, $storeId, $entityIds);
            }

            return $this->runMarkedStoreRebuild($indexer, $entityType, $storeCode, $storeId, $rebuildMarkName);
        } finally {
            $this->lockManager->unlock($lockName);
        }
    }

    private function runMarkedStoreRebuild(
        EntityIndexerInterface $indexer,
        string $entityType,
        string $storeCode,
        int $storeId,
        string $rebuildMarkName,
    ): bool {
        // The mark only saves other processes a wait, so a rebuild also runs without it.
        $marked = $this->lockManager->lock($rebuildMarkName, 0);

        try {
            return $this->runStoreReindex($indexer, $entityType, $storeCode, $storeId, []);
        } finally {
            if ($marked) {
                $this->lockManager->unlock($rebuildMarkName);
            }
        }
    }

    private function lockName(string $entityType, int $storeId): string
    {
        return "typesense_reindex_{$entityType}_{$storeId}";
    }

    private function rebuildMarkName(string $entityType, int $storeId): string
    {
        return "typesense_rebuild_{$entityType}_{$storeId}";
    }

    private function runStoreReindex(
        EntityIndexerInterface $indexer,
        string $entityType,
        string $storeCode,
        int $storeId,
        array $entityIds,
    ): bool {
        $this->logger->info("Reindexing {$entityType} for store {$storeCode} (ID: {$storeId})");

        // Its documents are written by Typesense itself: a versioned rebuild would discard them.
        if ($indexer instanceof SelfMaintainedEntityInterface) {
            if ($entityIds === []) {
                $indexer->provision($storeId, $storeCode);
            }
            return false;
        }

        // Store emulation alone keeps the caller's area code. Under another area (setup:upgrade runs recurring
        // reindexes as "crontab") the storefront theme cannot be resolved and loading its translations throws.
        return (bool) $this->appState->emulateAreaCode(
            Area::AREA_FRONTEND,
            fn (): bool => $this->reindexStoreEmulated($indexer, $entityType, $storeCode, $storeId, $entityIds),
        );
    }

    private function reindexStoreEmulated(
        EntityIndexerInterface $indexer,
        string $entityType,
        string $storeCode,
        int $storeId,
        array $entityIds,
    ): bool {
        // Documents are generated lazily, so building, importing and deleting must all happen inside emulation.
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            if ($entityIds === []) {
                return $this->reindexStoreFull($indexer, $entityType, $storeCode, $storeId);
            }

            $this->reindexStorePartial($indexer, $entityType, $storeCode, $storeId, $entityIds);

            return false;
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    private function reindexStoreFull(
        EntityIndexerInterface $indexer,
        string $entityType,
        string $storeCode,
        int $storeId,
    ): bool {
        $schema = ['fields' => $indexer->getSchemaFields()];
        if ($indexer instanceof CollectionSettingsProviderInterface) {
            $schema += $indexer->getCollectionSettings();
        }
        $zeroDowntime = $this->config->isZeroDowntimeEnabled($storeId);
        $schemaChanged = false;
        $existing = [];

        if ($zeroDowntime) {
            $collectionName = $this->zeroDowntimeService->startReindex($entityType, $storeCode, $schema, $storeId);
        } else {
            $collectionName = $this->nameResolver->resolve($entityType, $storeCode, $storeId);

            // An existing collection is reused as it is, so only a new one can bring a new schema.
            if (!$this->collectionManager->collectionExists($collectionName, $storeId)) {
                $this->collectionManager->createCollection($collectionName, ['name' => $collectionName] + $schema, $storeId);
                $schemaChanged = true;
            } else {
                $existing = $this->documentDeleter->existingIds($collectionName, $storeId);
            }
        }

        try {
            $documents = $indexer->buildDocuments([], $storeId);
            if ($existing !== []) {
                $documents = $this->trackRemaining($documents, $existing);
            }
            $stats = $this->importChecked($collectionName, $documents, $storeId);
            // Never prune a live collection after an incomplete scan or a rejected import.
            if ($existing !== []) {
                $this->documentDeleter->deleteByIds($collectionName, array_keys($existing), $storeId);
            }
        } catch (\Throwable $e) {
            if ($zeroDowntime) {
                $this->discardFailedBuild($collectionName, $storeId);
            }
            throw $e;
        }

        if ($zeroDowntime) {
            try {
                $schemaChanged = $this->zeroDowntimeService->finishReindex(
                    $entityType,
                    $storeCode,
                    $collectionName,
                    $storeId,
                );
            } catch (ApplierFailedException $e) {
                // Only this failure is raised before the swap; after it the new collection is live.
                $this->discardFailedBuild($collectionName, $storeId);
                throw $e;
            }
        }

        if ($entityType === 'product') {
            $this->importHistory->record(
                $this->nameResolver->resolve($entityType, $storeCode, $storeId),
                $collectionName,
            );
        }
        $this->logComplete($entityType, $storeCode, $stats);

        return $schemaChanged;
    }

    private function discardFailedBuild(string $collectionName, int $storeId): void
    {
        try {
            $this->collectionManager->deleteCollection($collectionName, $storeId);
            $this->logger->warning("Deleted partially built collection {$collectionName} after a failed reindex");
        } catch (\Throwable $e) {
            $this->logger->error(
                "Could not delete partially built collection {$collectionName}: {$e->getMessage()}",
                ['exception' => $e],
            );
        }
    }

    private function reindexStorePartial(
        EntityIndexerInterface $indexer,
        string $entityType,
        string $storeCode,
        int $storeId,
        array $entityIds,
    ): void {
        $collectionName = $this->nameResolver->resolve($entityType, $storeCode, $storeId);

        // A partial import into a missing target would create an index holding only the changed documents.
        if (!$this->aliasManager->aliasExists($collectionName, $storeId)
            && !$this->collectionManager->collectionExists($collectionName, $storeId)
        ) {
            $this->logger->info(
                "No index {$collectionName} for {$entityType}/{$storeCode}: full reindex required, skipping partial update",
            );
            return;
        }

        $yieldedIds = [];
        $documents = $this->collectYieldedIds($indexer->buildDocuments($entityIds, $storeId), $yieldedIds);
        $stats = $this->importChecked($collectionName, $documents, $storeId);

        // Entities the indexer no longer yields (deleted, disabled, out of scope) must not linger in the live index.
        $staleIds = array_values(array_diff(array_map($indexer->getDocumentId(...), $entityIds), $yieldedIds));
        if ($staleIds !== []) {
            $this->documentDeleter->deleteByIds($collectionName, $staleIds, $storeId);
        }

        $this->logComplete($entityType, $storeCode, $stats);
    }

    /**
     * @param iterable<array<string, mixed>> $documents
     * @param string[] $yieldedIds
     * @return \Generator<int, array<string, mixed>>
     */
    private function collectYieldedIds(iterable $documents, array &$yieldedIds): \Generator
    {
        foreach ($documents as $document) {
            $yieldedIds[] = (string) $document['id'];
            yield $document;
        }
    }

    private function logComplete(string $entityType, string $storeCode, array $stats): void
    {
        $this->logger->info("Reindex complete for {$entityType}/{$storeCode}: {$stats['success']}/{$stats['total']} docs");
    }

    /**
     * @param iterable<array<string, mixed>> $documents
     * @param array<int|string, true> $remaining
     * @return \Generator<int, array<string, mixed>>
     */
    private function trackRemaining(iterable $documents, array &$remaining): \Generator
    {
        foreach ($documents as $document) {
            unset($remaining[$document['id']]);
            yield $document;
        }
    }

    /**
     * @param iterable<array<string, mixed>> $documents
     * @return array{total: int, success: int, failed: int}
     */
    private function importChecked(string $collectionName, iterable $documents, int $storeId): array
    {
        $stats = $this->batchImportService->import($collectionName, $documents, $storeId);
        if ($stats['failed'] > 0) {
            throw new \RuntimeException(sprintf(
                'Typesense rejected %d of %d documents in %s',
                $stats['failed'],
                $stats['total'],
                $collectionName,
            ));
        }

        return $stats;
    }
}
