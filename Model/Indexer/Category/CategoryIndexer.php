<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Category;

use Magento\Framework\Indexer\ActionInterface;
use Magento\Framework\Mview\ActionInterface as MviewActionInterface;
use RunAsRoot\TypeSense\Model\Indexer\ReindexDispatcher;

class CategoryIndexer implements ActionInterface, MviewActionInterface
{
    public function __construct(
        private readonly ReindexDispatcher $dispatcher,
        private readonly CategoryProducts $products,
    ) {
    }

    public function executeFull(): void
    {
        $this->dispatcher->dispatch('category');
    }

    public function executeList(array $ids): void
    {
        $this->reindexIds($ids);
    }

    public function executeRow($id): void
    {
        $this->reindexIds([(int) $id]);
    }

    public function execute($ids): void
    {
        $this->reindexIds($ids);
    }

    /**
     * @param array<int|string> $ids
     */
    private function reindexIds(array $ids): void
    {
        // An empty list must not be dispatched, where it means a full reindex.
        if ($ids === []) {
            return;
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        $this->dispatcher->dispatch('category', $ids);
        $this->products->refresh($ids);
    }
}
