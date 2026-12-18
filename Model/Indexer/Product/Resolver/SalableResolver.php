<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product\Resolver;

use Magento\Catalog\Model\Product;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Reads stock through the CatalogInventory registry, so the module runs with and without MSI.
 * With MSI installed, its plugin answers the stock status from the stock of the website passed as scope.
 * Quantity increments come from the legacy stock item in both setups, which MSI also reads.
 */
class SalableResolver implements SalableResolverInterface
{
    public function __construct(
        private readonly StockRegistryInterface $stockRegistry,
        private readonly StockRegistryStorage $stockRegistryStorage,
        private readonly StoreManagerInterface $storeManager,
    ) {
    }

    public function isSalable(Product $product, int $storeId): bool
    {
        $productId = (int) $product->getId();
        // The registry caches per process, so a long-running consumer would keep reading the old status.
        $this->stockRegistryStorage->removeStockStatus($productId);
        $websiteId = (int) $this->storeManager->getStore($storeId)->getWebsiteId();

        return (bool) $this->stockRegistry->getStockStatus($productId, $websiteId)->getStockStatus();
    }

    public function getQtyIncrement(Product $product, int $storeId): float
    {
        $productId = (int) $product->getId();
        $this->stockRegistryStorage->removeStockItem($productId);
        $stockItem = $this->stockRegistry->getStockItem($productId);
        $increment = $stockItem->getEnableQtyIncrements() ? (float) $stockItem->getQtyIncrements() : 0.0;

        return $increment > 0 ? $increment : 1.0;
    }
}
