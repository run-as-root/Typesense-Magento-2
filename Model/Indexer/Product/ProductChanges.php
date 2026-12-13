<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

use Magento\Framework\Indexer\IndexerRegistry;
use Psr\Log\LoggerInterface;

/** Coalesce product, price and inventory callbacks belonging to the same write. */
class ProductChanges
{
    /** @var array<int, true>|null */
    private ?array $pending = null;

    public function __construct(
        private readonly IndexerRegistry $indexers,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Nested callbacks contribute to the outer save. Never deduplicate across independent writes. */
    public function batch(callable $write): mixed
    {
        if ($this->pending !== null) {
            return $write();
        }

        $this->pending = [];
        try {
            $result = $write();
        } finally {
            $ids = array_keys($this->pending);
            $this->pending = null;
        }
        $this->refresh($ids);
        return $result;
    }

    /**
     * Magento may forward some or all IDs through the price indexer. Include the rest on commit
     * only when the Typesense materialized view is not already responsible for them.
     *
     * @param int[] $ids
     */
    public function withSaveFallback(array $ids, callable $write): mixed
    {
        return $this->batch(function () use ($ids, $write) {
            $result = $write();
            if (!$this->indexers->get('typesense_product')->isScheduled()) {
                $this->defer($ids);
            }
            return $result;
        });
    }

    /** @param int[] $ids */
    public function defer(array $ids): bool
    {
        if ($this->pending === null) {
            return false;
        }
        foreach ($ids as $id) {
            $this->pending[(int) $id] = true;
        }
        return true;
    }

    /** @param int[] $ids */
    public function refresh(array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id) => $id > 0)));
        if (!$ids || $this->defer($ids)) {
            return;
        }

        $indexer = $this->indexers->get('typesense_product');
        try {
            $indexer->reindexList($ids);
        } catch (\Throwable $e) {
            // The originating operation has committed. Let Magento's next invalid-index run recover.
            $indexer->invalidate();
            $this->logger->error('Could not update Typesense products after a catalog change.', ['exception' => $e]);
        }
    }
}
