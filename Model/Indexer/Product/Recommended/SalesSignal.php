<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product\Recommended;

use Magento\Catalog\Model\Product;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;

/**
 * The sales count as a share of the configured full score, so a product sold that often or more scores 1.
 */
class SalesSignal implements RecommendedSignalInterface
{
    public function __construct(
        private readonly TypeSenseConfigInterface $config,
    ) {
    }

    public function getValue(Product $product, array $document, int $storeId): float
    {
        $salesCount = (int) ($document['sales_count'] ?? 0);

        return min(1.0, $salesCount / $this->config->getRecommendedSalesFullScore($storeId));
    }
}
