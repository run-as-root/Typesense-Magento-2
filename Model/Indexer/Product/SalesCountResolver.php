<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;

/**
 * Ordered quantity from Magento's bestseller statistics of one store view, a composite product
 * counting the sales of its children too. One batch is held at a time; the next preload replaces it.
 */
class SalesCountResolver implements SalesCountResolverInterface
{
    private ?int $loadedStoreId = null;

    /** @var array<int, int> */
    private array $counts = [];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly TypeSenseConfigInterface $config,
        private readonly TimezoneInterface $timezone,
    ) {
    }

    public function preload(array $productIds, int $storeId): void
    {
        $this->loadedStoreId = $storeId;
        $this->counts = array_fill_keys($productIds, 0);

        if ($productIds === []) {
            return;
        }

        $connection = $this->resourceConnection->getConnection();
        $salesTable = $this->resourceConnection->getTableName('sales_bestsellers_aggregated_daily');

        if (!$connection->isTableExists($salesTable)) {
            return;
        }

        $childIdsByParent = $this->loadChildIds($productIds);
        $queriedIds = $productIds;
        foreach ($childIdsByParent as $childIds) {
            $queriedIds = [...$queriedIds, ...$childIds];
        }

        $select = $connection->select()
            ->from($salesTable, ['product_id', 'qty_ordered' => new \Zend_Db_Expr('SUM(qty_ordered)')])
            ->where('store_id = ?', $storeId)
            ->where('product_id IN (?)', array_values(array_unique($queriedIds)))
            ->group('product_id');

        $periodDays = $this->config->getSalesCountPeriodDays($storeId);
        if ($periodDays > 0) {
            $from = $this->timezone->scopeDate($storeId)->modify("-{$periodDays} days")->format('Y-m-d');
            $select->where('period >= ?', $from);
        }

        $quantities = [];
        foreach ($connection->fetchAll($select) as $row) {
            $quantities[(int) $row['product_id']] = (int) $row['qty_ordered'];
        }

        foreach ($productIds as $productId) {
            $this->counts[$productId] = $quantities[$productId] ?? 0;
            foreach ($childIdsByParent[$productId] ?? [] as $childId) {
                $this->counts[$productId] += $quantities[$childId] ?? 0;
            }
        }
    }

    public function getSalesCount(int $productId, int $storeId): int
    {
        if ($this->loadedStoreId !== $storeId || !isset($this->counts[$productId])) {
            $this->preload([$productId], $storeId);
        }

        return $this->counts[$productId];
    }

    /**
     * @param int[] $parentIds
     * @return array<int, int[]>
     */
    private function loadChildIds(array $parentIds): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName('catalog_product_relation'), ['parent_id', 'child_id'])
            ->where('parent_id IN (?)', $parentIds);

        $childIdsByParent = [];
        foreach ($connection->fetchAll($select) as $row) {
            $childIdsByParent[(int) $row['parent_id']][(int) $row['child_id']] = (int) $row['child_id'];
        }

        return array_map('array_values', $childIdsByParent);
    }
}
