<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;

class ReviewRefreshIds
{
    private const string REFRESH_VARIANTS_PATH = 'run_as_root_typesense/indexing/review_refresh_variants';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ResourceConnection $resource,
    ) {
    }

    /** @return int[] */
    public function forProduct(int $productId): array
    {
        if (!$this->scopeConfig->isSetFlag(self::REFRESH_VARIANTS_PATH)) {
            return [$productId];
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->distinct()
            ->from($this->resource->getTableName('catalog_product_relation'), ['child_id'])
            ->where('parent_id = ?', $productId);

        $childIds = array_map('intval', $connection->fetchCol($select));

        return array_values(array_unique([$productId, ...$childIds]));
    }
}
