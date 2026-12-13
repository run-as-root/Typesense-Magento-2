<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Plugin\Catalog;

use Magento\Catalog\Model\Product\Action;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;

class MassAttributeChange
{
    public function __construct(private readonly ProductChanges $changes)
    {
    }

    /** @param int[] $productIds */
    public function aroundUpdateAttributes(
        Action $subject,
        callable $proceed,
        array $productIds,
        array $attrData,
        mixed $storeId,
    ): Action {
        return $this->changes->withSaveFallback(
            $productIds,
            static fn () => $proceed($productIds, $attrData, $storeId),
        );
    }
}
