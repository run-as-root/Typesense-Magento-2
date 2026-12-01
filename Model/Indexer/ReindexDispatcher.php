<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer;

use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Queue\Publisher\ReindexPublisher;

/**
 * Entry point of the Magento indexers (indexer:reindex, admin, "Update on Save" and "Update by Schedule"): with
 * "Use Message Queue" on, the work is published for typesenseReindexConsumer instead of being done in the caller's
 * process. The consumer, typesense:reindex and the nightly cron job call the orchestrator directly.
 */
class ReindexDispatcher
{
    public function __construct(
        private readonly IndexerOrchestrator $orchestrator,
        private readonly ReindexPublisher $publisher,
        private readonly TypeSenseConfigInterface $config,
    ) {
    }

    /**
     * @param int[] $entityIds empty for a full reindex of the entity type
     */
    public function dispatch(string $entityType, array $entityIds = []): void
    {
        if ($this->config->isQueueEnabled()) {
            $this->publisher->publish($entityType, null, $entityIds);

            return;
        }

        $this->orchestrator->reindex($entityType, $entityIds);
    }
}
