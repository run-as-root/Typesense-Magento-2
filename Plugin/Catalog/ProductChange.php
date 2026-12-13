<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Plugin\Catalog;

use Magento\Catalog\Model\Product;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;

class ProductChange
{
    public function __construct(private readonly ProductChanges $changes)
    {
    }

    /** Magento registers this callback for every product save, including non-price changes. */
    public function aroundPriceReindexCallback(Product $subject, callable $proceed): mixed
    {
        return $this->changes->withSaveFallback([(int) $subject->getId()], $proceed);
    }

    public function aroundAfterDeleteCommit(Product $subject, callable $proceed): mixed
    {
        return $this->changes->withSaveFallback([(int) $subject->getId()], $proceed);
    }
}
