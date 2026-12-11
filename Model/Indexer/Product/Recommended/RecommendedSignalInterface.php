<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product\Recommended;

use Magento\Catalog\Model\Product;

/**
 * One input of the recommended score. Its code is the item key it is registered under in the
 * `signals` argument of RecommendedScoreCalculator; the weight is the setting `recommended_sort/<code>_weight`.
 */
interface RecommendedSignalInterface
{
    /**
     * @param array<string, mixed> $document the product's document as built so far
     * @return float 0 (no contribution) to 1 (full contribution)
     */
    public function getValue(Product $product, array $document, int $storeId): float;
}
