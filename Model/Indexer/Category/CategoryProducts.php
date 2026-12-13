<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Category;

use Magento\Framework\App\ResourceConnection;
use RunAsRoot\TypeSense\Model\Indexer\IndexableStoreResolver;
use RunAsRoot\TypeSense\Model\Indexer\ReindexDispatcher;

/** Products embed the names, anchor membership and positions of their category ancestors. */
class CategoryProducts
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ReindexDispatcher $dispatcher,
        private readonly IndexableStoreResolver $stores,
    ) {
    }

    /** @param list<int> $categoryIds */
    public function refresh(array $categoryIds): void
    {
        if ($categoryIds === [] || $this->stores->getStores('product') === []) {
            return;
        }

        $connection = $this->resource->getConnection();
        $categories = $this->resource->getTableName('catalog_category_entity');
        $paths = $connection->fetchCol(
            $connection->select()->from($categories, ['path'])->where('entity_id IN (?)', $categoryIds),
        );
        if (count($paths) < count($categoryIds)) {
            // A deleted subtree has already lost its assignment rows, including cascaded deletes.
            $this->dispatcher->dispatch('product');
            return;
        }

        $links = $this->resource->getTableName('catalog_category_product');
        $select = $connection->select()->distinct()->from(['link' => $links], ['product_id'])
            ->join(['category' => $categories], 'category.entity_id = link.category_id', [])
            ->where('link.category_id IN (?)', $categoryIds);
        foreach ($paths as $path) {
            $select->orWhere('category.path LIKE ?', $path . '/%');
        }

        $ids = array_map('intval', $connection->fetchCol($select));
        foreach (array_chunk($ids, 200) as $batch) {
            $this->dispatcher->dispatch('product', $batch);
        }
    }
}
