<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

/** Optional for custom review resolvers that implement the original per-product contract. */
interface ReviewBatchLoaderInterface extends ReviewResolverInterface
{
    /** @param int[] $productIds */
    public function preload(array $productIds, int $storeId): void;
}
