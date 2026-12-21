<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Lock\LockManagerInterface;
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

    /** Seconds an update waits for the store view before it looks for a rebuild again. */
    private const LOCK_WAIT_SLICE = 5;

    /** Seconds: another process that checks the mark can hold it for a moment. */
    private const REBUILD_MARK_TIMEOUT = 2;

    private const PENDING_UPDATE_BATCH_SIZE = 500;

    /** A partial update holds the store view without a mark, so it takes over only a little of what is noted. */
    private const PENDING_UPDATE_BATCHES_PER_UPDATE = 1;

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
        private readonly PendingUpdates $pendingUpdates,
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

        $store = null;
        foreach ($this->storeResolver->getStores($entityType) as $indexableStore) {
            if ((int) $indexableStore->getId() === $storeId) {
                $store = $indexableStore;
                break;
            }
        }

        if ($store === null) {
            $this->logger->info("Skipping {$entityType} for store ID {$storeId}: store is not indexable");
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
     * One process at a time writes a store view. A rebuild replaces the live collection, so an update that arrives
     * during it is not written into the collection that is leaving: it is noted and applied after the swap.
     */
    private function guardedStoreReindex(
        EntityIndexerInterface $indexer,
        string $entityType,
        string $storeCode,
        int $storeId,
        array $entityIds,
    ): bool {
        if ($entityIds === []) {
            return $this->guardedStoreRebuild($indexer, $entityType, $storeCode, $storeId);
        }

        $this->guardedStoreUpdate($indexer, $entityType, $storeCode, $storeId, $entityIds);

        return false;
    }

    private function guardedStoreRebuild(
        EntityIndexerInterface $indexer,
        string $entityType,
        string $storeCode,
        int $storeId,
    ): bool {
        $lockName = $this->lockName($entityType, $storeId);
        if (!$this->lockManager->lock($lockName, self::LOCK_TIMEOUT)) {
            throw new \RuntimeException("Timed out waiting to update {$entityType} for store {$storeCode}");
        }

        try {
            return $this->runMarkedStoreRebuild($indexer, $entityType, $storeCode, $storeId);
        } finally {
            $this->lockManager->unlock($lockName);
        }
    }

    private function runMarkedStoreRebuild(
        EntityIndexerInterface $indexer,
        string $entityType,
        string $storeCode,
        int $storeId,
    ): bool {
        $rebuildMarkName = $this->rebuildMarkName($entityType, $storeId);
        $marked = $this->lockManager->lock($rebuildMarkName, self::REBUILD_MARK_TIMEOUT);
        if (!$marked) {
            $this->logger->warning("Could not mark the {$entityType} rebuild of store {$storeCode}");
        }

        try {
            return $this->runStoreReindex($indexer, $entityType, $storeCode, $storeId, []);
        } finally {
            // Also after a failed rebuild: the noted entities then go into the collection that stayed live.
            if ($marked) {
                // The bulk goes in while updates are still noted, so they don't wait for it.
                $this->applyPendingUpdates($indexer, $entityType, $storeCode, $storeId, PHP_INT_MAX);
                $this->releaseRebuildMark($rebuildMarkName);
            }
            // Every update that left its entities to this rebuild has noted them before the mark was gone.
            $this->applyPendingUpdates($indexer, $entityType, $storeCode, $storeId, PHP_INT_MAX);
        }
    }

    private function releaseRebuildMark(string $rebuildMarkName): void
    {
        try {
            $this->lockManager->unlock($rebuildMarkName);
        } catch (\Throwable $e) {
            // The rebuild itself is done: its result must reach the caller.
            $this->logger->error("Could not release {$rebuildMarkName}: {$e->getMessage()}", ['exception' => $e]);
        }
    }

    /**
     * A timeout is a retryable failure.
     *
     * @param int[] $entityIds
     */
    private function guardedStoreUpdate(
        EntityIndexerInterface $indexer,
        string $entityType,
        string $storeCode,
        int $storeId,
        array $entityIds,
    ): void {
        $lockName = $this->lockName($entityType, $storeId);

        for ($waited = 0; $waited < self::LOCK_TIMEOUT; $waited += self::LOCK_WAIT_SLICE) {
            if ($this->leaveToRunningRebuild($entityType, $storeId, $entityIds)) {
                $this->logger->info("Left {$entityType} updates of store {$storeCode} to its running rebuild");

                return;
            }

            if (!$this->lockManager->lock($lockName, self::LOCK_WAIT_SLICE)) {
                continue;
            }

            try {
                $this->runStoreReindex($indexer, $entityType, $storeCode, $storeId, $entityIds);
                // What a rebuild could not apply itself, for example because its process was stopped.
                $this->applyPendingUpdates(
                    $indexer,
                    $entityType,
                    $storeCode,
                    $storeId,
                    self::PENDING_UPDATE_BATCHES_PER_UPDATE,
                );
            } finally {
                $this->lockManager->unlock($lockName);
            }

            return;
        }

        throw new \RuntimeException("Timed out waiting to update {$entityType} for store {$storeCode}");
    }

    /**
     * @param int[] $entityIds
     */
    private function leaveToRunningRebuild(string $entityType, int $storeId, array $entityIds): bool
    {
        $rebuildMarkName = $this->rebuildMarkName($entityType, $storeId);
        if (!$this->lockManager->isLocked($rebuildMarkName)) {
            return false;
        }

        $this->pendingUpdates->add($entityType, $storeId, $entityIds);

        // The rebuild reads the noted entities once more after it released the mark. A mark that is gone by now
        // may have been released before they were noted, so this update has to write them itself.
        return $this->lockManager->isLocked($rebuildMarkName);
    }

    /**
     * The caller holds the store lock. Entities that are noted while this runs are left for the next run.
     */
    private function applyPendingUpdates(
        EntityIndexerInterface $indexer,
        string $entityType,
        string $storeCode,
        int $storeId,
        int $maxBatches,
    ): void {
        try {
            $lastId = $this->pendingUpdates->lastId($entityType, $storeId);
            if ($lastId === 0) {
                return;
            }

            for ($batch = 0; $batch < $maxBatches; $batch++) {
                $entityIds = $this->pendingUpdates->getBatch(
                    $entityType,
                    $storeId,
                    $lastId,
                    self::PENDING_UPDATE_BATCH_SIZE,
                );
                if ($entityIds === []) {
                    return;
                }

                $this->applyPendingBatch($indexer, $entityType, $storeCode, $storeId, $entityIds, $lastId);
            }
        } catch (\Throwable $e) {
            $this->logger->error(
                "Could not apply pending {$entityType} updates of store {$storeCode}: {$e->getMessage()}",
                ['exception' => $e],
            );
        }
    }

    /**
     * A batch gets one attempt: entities that cannot be written are logged and dropped, so they never hold up
     * the others.
     *
     * @param int[] $entityIds
     */
    private function applyPendingBatch(
        EntityIndexerInterface $indexer,
        string $entityType,
        string $storeCode,
        int $storeId,
        array $entityIds,
        int $lastId,
    ): void {
        try {
            $this->runStoreReindex($indexer, $entityType, $storeCode, $storeId, $entityIds);
        } catch (\Throwable $e) {
            $this->logger->error(
                "Dropped pending {$entityType} updates of store {$storeCode}: {$e->getMessage()}",
                ['exception' => $e, 'entity_ids' => $entityIds],
            );
        }

        $this->pendingUpdates->remove($entityType, $storeId, $entityIds, $lastId);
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
