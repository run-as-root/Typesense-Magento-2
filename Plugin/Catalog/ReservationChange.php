<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Plugin\Catalog;

use Magento\Catalog\Model\ResourceModel\Product;
use Magento\InventoryIndexer\Model\Queue\UpdateIndexSalabilityStatus;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;

class ReservationChange
{
    public function __construct(
        private readonly Product $products,
        private readonly ProductChanges $changes,
    ) {
    }

    /**
     * MSI returns only changed SKUs after writing their stock status. False means sold out.
     *
     * @param array<string, bool> $result
     * @return array<string, bool>
     */
    public function afterExecute(UpdateIndexSalabilityStatus $subject, array $result): array
    {
        if ($result !== []) {
            $skus = array_map('strval', array_keys($result));
            $this->changes->refresh(array_values($this->products->getProductsIdsBySkus($skus)));
        }

        return $result;
    }
}
