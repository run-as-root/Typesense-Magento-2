<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Store\Model\App\Emulation;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;
use RunAsRoot\TypeSense\Model\Indexer\EntityIndexerPool;
use RunAsRoot\TypeSense\Model\Indexer\IndexerOrchestrator;
use Typesense\Exceptions\ObjectNotFound;

class DocumentAudit
{
    private const FIELDS = [
        'sku', 'name', 'visibility', 'in_stock', 'price', 'final_price', 'regular_price',
        'category_ids', 'rating_summary', 'review_count',
    ];

    public function __construct(
        private readonly Product $products,
        private readonly EntityIndexerPool $pool,
        private readonly TypeSenseClientFactoryInterface $clients,
        private readonly State $state,
        private readonly Emulation $emulation,
        private readonly IndexerOrchestrator $orchestrator,
        private readonly ParentIdResolver $parents,
    ) {
    }

    /**
     * @param string[] $skus
     * @param string[] $ids
     * @return int[]
     */
    public function resolve(array $skus, array $ids): array
    {
        if (count($skus) + count($ids) > 100) {
            throw new \InvalidArgumentException('Check at most 100 products per call.');
        }
        foreach ($ids as $id) {
            if (!ctype_digit($id) || (int) $id <= 0 || (string) (int) $id !== $id) {
                throw new \InvalidArgumentException('Each --id must be a positive product ID.');
            }
        }
        if ($skus) {
            $matches = $this->products->getProductsIdsBySkus($skus);
            if (array_diff($skus, array_keys($matches))) {
                throw new \InvalidArgumentException('Unknown SKU. Use --id for deleted products.');
            }
            $ids = [...$ids, ...array_values($matches)];
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * @param int[] $ids
     * @return array<int, string> differences keyed by Magento product ID
     */
    public function compare(int $storeId, string $alias, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $expected = $this->state->emulateAreaCode(Area::AREA_FRONTEND, function () use ($storeId, $ids): array {
            $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
            try {
                $indexer = $this->pool->getIndexer('product');
                return array_column(iterator_to_array($indexer->buildDocuments($ids, $storeId), false), null, 'id');
            } finally {
                $this->emulation->stopEnvironmentEmulation();
            }
        });

        $client = $this->clients->create($storeId);
        $collection = $client->collections[$alias];
        $collection->retrieve();
        $differences = [];
        foreach ($ids as $id) {
            try {
                $actual = $collection->documents[(string) $id]->retrieve();
            } catch (ObjectNotFound) {
                if (isset($expected[$id])) {
                    $differences[$id] = 'missing';
                }
                continue;
            }
            if (!isset($expected[$id])) {
                $differences[$id] = 'obsolete';
                continue;
            }
            $fields = $this->changedFields($expected[$id], $actual);
            if ($fields) {
                $differences[$id] = 'changed ' . implode(', ', $fields);
            }
        }
        return $differences;
    }

    /** @return list<string> */
    public function changedFields(array $expected, array $actual): array
    {
        $fields = [];
        foreach (self::FIELDS as $field) {
            $a = $expected[$field] ?? null;
            $b = $actual[$field] ?? null;
            if ($field === 'category_ids' && is_array($a) && is_array($b)) {
                sort($a);
                sort($b);
            }
            if (in_array($field, ['price', 'final_price', 'regular_price'], true) && is_numeric($a) && is_numeric($b)) {
                // Typesense stores single-precision floats.
                if (pack('f', (float) $a) === pack('f', (float) $b)) {
                    continue;
                }
            }
            if ($a !== $b) {
                $fields[] = $field;
            }
        }
        return $fields;
    }

    /** @param int[] $ids */
    public function repair(int $storeId, array $ids): void
    {
        if ($ids) {
            $this->orchestrator->repairProducts(
                $storeId,
                array_values(array_unique([...$ids, ...$this->parents->getParentIds($ids)])),
            );
        }
    }
}
