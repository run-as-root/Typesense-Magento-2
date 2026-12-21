<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer;

use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Queue\Publisher\ReindexPublisher;

/**
 * Entry point of the Magento indexers (indexer:reindex, admin, "Update on Save" and "Update by Schedule") and of the
 * scheduled full rebuild: with "Use Message Queue" on, the work is published for typesenseReindexConsumer instead of
 * being done in the caller's process. The consumer and typesense:reindex call the orchestrator directly.
 */
class ReindexDispatcher
{
    public function __construct(
        private readonly IndexerOrchestrator $orchestrator,
        private readonly ReindexPublisher $publisher,
        private readonly TypeSenseConfigInterface $config,
        private readonly IndexableStoreResolver $storeResolver,
        private readonly EntityIndexerPool $indexerPool,
    ) {
    }

    /**
     * Full reindex of every entity type.
     */
    public function dispatchAll(): void
    {
        if (!$this->config->isQueueEnabled()) {
            $this->orchestrator->reindexAll();

            return;
        }

        foreach (array_keys($this->indexerPool->getAll()) as $entityType) {
            $this->dispatch($entityType);
        }
    }

    /**
     * @param int[] $entityIds empty for a full reindex of the entity type
     */
    public function dispatch(string $entityType, array $entityIds = []): void
    {
        if ($this->config->isQueueEnabled()) {
            if ($entityIds !== []) {
                $this->publisher->publish($entityType, null, $entityIds);

                return;
            }

            // One message per store view, so several consumer processes can rebuild stores in parallel.
            foreach ($this->storeResolver->getStores($entityType) as $store) {
                $this->publisher->publish($entityType, (int) $store->getId(), []);
            }

            return;
        }

        $this->orchestrator->reindex($entityType, $entityIds);
    }
}
