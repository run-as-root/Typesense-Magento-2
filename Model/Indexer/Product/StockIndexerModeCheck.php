<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

use Magento\Framework\Indexer\IndexerRegistry;

class StockIndexerModeCheck
{
    public function __construct(
        private readonly IndexerRegistry $indexers,
    ) {
    }

    public function hasDifferentModes(): bool
    {
        $productScheduled = $this->indexers->get('typesense_product')->isScheduled();
        $stockScheduled = $this->indexers->get('cataloginventory_stock')->isScheduled();

        return $productScheduled !== $stockScheduled;
    }
}
