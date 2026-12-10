<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product\Recommended;

use Magento\Catalog\Model\Product;

class NewSignal implements RecommendedSignalInterface
{
    public function getValue(Product $product, array $document, int $storeId): float
    {
        return ($document['is_new'] ?? false) ? 1.0 : 0.0;
    }
}
