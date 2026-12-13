<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Plugin\Catalog;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Model\AbstractModel;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;

class ProductWrite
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
}
