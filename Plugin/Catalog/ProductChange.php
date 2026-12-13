<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Plugin\Catalog;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Model\AbstractModel;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;

class ProductChange
{
    public function __construct(private readonly ProductChanges $changes)
    {
    }

    /** Stock and product price callbacks can both reindex the same product on commit. */
    public function aroundSave(ProductResource $subject, callable $proceed, AbstractModel $product): mixed
    {
        return $this->changes->batch(static fn () => $proceed($product));
    }

    public function aroundDelete(ProductResource $subject, callable $proceed, AbstractModel $product): mixed
    {
        return $this->changes->batch(static fn () => $proceed($product));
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
