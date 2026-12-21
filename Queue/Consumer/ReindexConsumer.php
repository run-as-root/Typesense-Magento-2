<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Queue\Consumer;

use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\IndexerOrchestratorInterface;
use RunAsRoot\TypeSense\Model\Indexer\EntityIndexerPool;
use RunAsRoot\TypeSense\Model\Indexer\StoreRebuildingException;
use RunAsRoot\TypeSense\Queue\Publisher\ReindexPublisher;

class ReindexConsumer
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly IndexerOrchestratorInterface $orchestrator,
        private readonly EntityIndexerPool $indexers,
        private readonly LoggerInterface $logger,
        private readonly ReindexPublisher $publisher,
    ) {
    }

    public function process(string $message): void
    {
        $payload = json_decode($message);
        $data = is_object($payload) ? get_object_vars($payload) : [];
        if (!$this->isValid($data)) {
            $this->logger->error('Discarded malformed Typesense reindex message.');
            return;
        }

        $entityType = $data['entity_type'];
        $entityIds = $data['entity_ids'] ?? [];
        $storeId = $data['store_id'] ?? 0;

        try {
            if ($entityIds !== []) {
                $this->update($entityType, $storeId, $entityIds);
            } elseif ($entityType && $storeId > 0) {
                $this->orchestrator->reindexStore($entityType, $storeId);
            } elseif ($entityType !== null) {
                $this->orchestrator->reindex($entityType, $entityIds);
            } else {
                $this->orchestrator->reindexAll();
            }
        } catch (StoreRebuildingException) {
            // Not a failed attempt: the follow-up waits again, behind the other follow-ups.
            $this->publisher->publish($entityType, $storeId, $entityIds, $data['attempt'] ?? 0);
        } catch (\Throwable $e) {
            $this->logger->error('TypeSense queue reindex failed: ' . $e->getMessage(), [
                'entity_type' => $entityType,
                'store_id' => $storeId,
                'count' => count($entityIds),
            ]);

            // Never rethrow: Magento's consumer rejects the message without requeue and mview has
            // already advanced, so the ids would be lost. A full reindex is too costly to loop on.
            if ($entityType && $entityIds !== []) {
                $this->retry($entityType, $data, $entityIds);
            }
        }
    }

    /**
     * A message for all stores updates the free ones at once and leaves each busy store, above all one in a full
     * rebuild, to a follow-up message of its own. A follow-up names its store and waits for it, in a queue of its
     * own, so no rebuild holds back the updates of the other stores.
     *
     * @param int[] $entityIds
     */
    private function update(string $entityType, int $storeId, array $entityIds): void
    {
        if ($storeId > 0) {
            $this->orchestrator->reindexStoreEntities($entityType, $storeId, $entityIds);

            return;
        }

        foreach ($this->orchestrator->reindexIdleStores($entityType, $entityIds) as $busyStoreId) {
            $this->publisher->publish($entityType, $busyStoreId, $entityIds);
        }
    }

    /** @param array<mixed> $data */
    private function isValid(array $data): bool
    {
        // A misspelt IDs field would otherwise turn a partial update into a full rebuild.
        if (!array_key_exists('entity_type', $data)
            || array_diff(array_keys($data), ['entity_type', 'entity_ids', 'store_id', 'attempt'])
        ) {
            return false;
        }
        $type = $data['entity_type'];
        $store = $data['store_id'] ?? null;
        $ids = array_key_exists('entity_ids', $data) ? $data['entity_ids'] : [];
        $attempt = array_key_exists('attempt', $data) ? $data['attempt'] : 0;
        if (!is_array($ids) || !array_is_list($ids)
            || ($store !== null && (!is_int($store) || $store <= 0))
            || !is_int($attempt) || $attempt < 0 || $attempt >= self::MAX_ATTEMPTS
        ) {
            return false;
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                return false;
            }
        }

        // Older publishers omitted entity_ids for full rebuilds. Only explicit null means all entities.
        return $type === null
            ? $ids === [] && $store === null
            : is_string($type) && $this->indexers->hasIndexer($type);
    }

    /**
     * @param array<string, mixed> $data
     * @param int[] $entityIds
     */
    private function retry(string $entityType, array $data, array $entityIds): void
    {
        $nextAttempt = (int) ($data['attempt'] ?? 0) + 1;

        if ($nextAttempt >= self::MAX_ATTEMPTS) {
            $this->logger->error(sprintf(
                'TypeSense partial reindex of %s gave up after %d attempts; the next full reindex will pick these ids up.',
                $entityType,
                self::MAX_ATTEMPTS,
            ), [
                'entity_type' => $entityType,
                'entity_ids' => $entityIds,
            ]);

            return;
        }

        $storeId = isset($data['store_id']) ? (int) $data['store_id'] : null;
        $this->publisher->publish($entityType, $storeId, $entityIds, $nextAttempt);
    }
}
