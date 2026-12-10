<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

interface SalesCountResolverInterface
{
    /**
     * @param int[] $productIds
     */
    public function preload(array $productIds, int $storeId): void;

    public function getSalesCount(int $productId, int $storeId): int;
}
