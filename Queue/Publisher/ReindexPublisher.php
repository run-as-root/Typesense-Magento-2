<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Queue\Publisher;

use Magento\Framework\MessageQueue\PublisherInterface;

/**
 * Product work has its own queues, so a full product rebuild and the partial product updates never wait for each
 * other in line. Every other entity type shares the general queue. An update of one store view is a follow-up that
 * may wait for a rebuild of that store view, so it has a queue of its own, too.
 */
class ReindexPublisher
{
    public const PRODUCT_FULL_TOPIC = 'typesense.reindex.product.full';
    public const PRODUCT_PARTIAL_TOPIC = 'typesense.reindex.product.partial';
    public const FOLLOW_UP_TOPIC = 'typesense.reindex.follow_up';

    private const TOPIC = 'typesense.reindex';

    private const PRODUCT_ENTITY_TYPE = 'product';

    public function __construct(
        private readonly PublisherInterface $publisher,
    ) {
    }

    /**
     * @param int[] $entityIds
     */
    public function publish(
        ?string $entityType = null,
        ?int $storeId = null,
        array $entityIds = [],
        int $attempt = 0,
    ): void {
        $message = json_encode([
            'entity_type' => $entityType,
            'store_id' => $storeId,
            'entity_ids' => array_values(array_map('intval', $entityIds)),
            'attempt' => $attempt,
        ]);

        $this->publisher->publish($this->resolveTopic($entityType, $storeId, $entityIds), $message);
    }

    /**
     * @param int[] $entityIds
     */
    private function resolveTopic(?string $entityType, ?int $storeId, array $entityIds): string
    {
        if ($storeId !== null && $entityIds !== []) {
            return self::FOLLOW_UP_TOPIC;
        }

        if ($entityType !== self::PRODUCT_ENTITY_TYPE) {
            return self::TOPIC;
        }

        return $entityIds === [] ? self::PRODUCT_FULL_TOPIC : self::PRODUCT_PARTIAL_TOPIC;
    }
}
