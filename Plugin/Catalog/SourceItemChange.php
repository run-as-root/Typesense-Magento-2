<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Plugin\Catalog;

use Magento\Catalog\Model\ResourceModel\Product;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;

class SourceItemChange
{
    public function __construct(
        private readonly Product $products,
        private readonly ProductChanges $changes,
    ) {
    }

    /**
     * Only the default source is copied to the legacy stock item that the product view watches.
     * Saves on other sources change salability in their stocks without any product write.
     *
     * @param SourceItemInterface[] $sourceItems
     */
    public function afterExecute(SourceItemsSaveInterface $subject, mixed $result, array $sourceItems): mixed
    {
        $skus = [];
        foreach ($sourceItems as $sourceItem) {
            $skus[(string) $sourceItem->getSku()] = true;
        }
        if ($skus !== []) {
            $skus = array_map('strval', array_keys($skus));
            $this->changes->refresh(array_values($this->products->getProductsIdsBySkus($skus)));
        }

        return $result;
    }
}
