<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Observer;

use Magento\Catalog\Model\Category;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Curation\CategoryMerchandisingSync;
use RunAsRoot\TypeSense\Model\VirtualRule\VirtualRuleCacheInvalidator;

/** MView only records scheduled changes. Realtime indexing must read committed data. */
class CatalogChange implements ObserverInterface
{
    public function __construct(
        private readonly IndexerRegistry $indexers,
        private readonly StoreManagerInterface $stores,
        private readonly TypeSenseConfigInterface $config,
        private readonly VirtualRuleCacheInvalidator $invalidator,
        private readonly CategoryMerchandisingSync $merchandising,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $entity = $event->getData('category') ?? $event->getData('object');
        if (!$entity || !$entity->getId()) {
            return;
        }

        $isCategory = $entity instanceof Category;
        $indexer = $this->indexers->get($isCategory ? 'typesense_category' : 'typesense_cms_page');
        $id = (int) $entity->getId();
        try {
            if ($isCategory && ($event->getName() !== 'catalog_category_save_commit_after'
                || $entity->isObjectNew() || $entity->dataHasChangedFor('is_active')
                || $entity->dataHasChangedFor('parent_id'))
            ) {
                $this->refreshTree($entity, (int) $event->getData('prev_parent_id'));
            }
            if (!$indexer->isScheduled()) {
                $indexer->reindexRow($id);
            }
        } catch (\Throwable $e) {
            // A remote outage after commit must not make a successful Magento save look like a failed one.
            $indexer->invalidate();
            if ($isCategory) {
                $this->indexers->get('typesense_product')->invalidate();
            }
            $this->logger->error("Typesense update failed after saving entity {$id}", ['exception' => $e]);
        }
    }

    private function refreshTree(Category $category, int $previousParent): void
    {
        $roots = array_unique(array_filter([(int) $category->getId(), (int) $category->getParentId(), $previousParent]));
        foreach ($this->stores->getStores() as $store) {
            $storeId = (int) $store->getId();
            if (!$this->config->isEnabled($storeId)) {
                continue;
            }
            $cleared = [];
            foreach ($roots as $root) {
                array_push($cleared, ...$this->invalidator->invalidate($root, $storeId));
            }
            foreach (array_unique($cleared) as $categoryId) {
                $this->merchandising->sync($categoryId, $storeId, (string) $store->getCode());
            }
        }
    }
}
