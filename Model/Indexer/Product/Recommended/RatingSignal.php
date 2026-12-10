<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product\Recommended;

use Magento\Catalog\Model\Product;

class RatingSignal implements RecommendedSignalInterface
{
    public function getValue(Product $product, array $document, int $storeId): float
    {
        return (float) ($document['rating_summary'] ?? 0) / 100;
    }
}
