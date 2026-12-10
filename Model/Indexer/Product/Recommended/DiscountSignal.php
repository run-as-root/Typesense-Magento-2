<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product\Recommended;

use Magento\Catalog\Model\Product;

/**
 * The discount of the final price against the regular price, rounded to a whole percent.
 */
class DiscountSignal implements RecommendedSignalInterface
{
    public function getValue(Product $product, array $document, int $storeId): float
    {
        $finalPrice = (float) ($document['final_price'] ?? 0);
        $regularPrice = (float) ($document['regular_price'] ?? 0);
        if ($regularPrice <= 0.0 || $finalPrice >= $regularPrice) {
            return 0.0;
        }

        return round(100 - $finalPrice / $regularPrice * 100) / 100;
    }
}
