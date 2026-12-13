<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\VirtualRule;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\Category;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Indexer\CacheContextFactory;
use RunAsRoot\TypeSense\Api\CategoryVirtualRuleRepositoryInterface;

class VirtualRuleCacheInvalidator
{
    public function __construct(
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly CategoryVirtualRuleRepositoryInterface $ruleRepository,
        private readonly CacheContextFactory $cacheContextFactory,
        private readonly ManagerInterface $events,
    ) {
    }

    /**
     * @return int[] IDs of every category whose cache was actually cleared: self + ancestors
     *     that had a rule row with a non-null cache, plus every category that mirrors any of
     *     those (via virtual_category_root_id), transitively (mirror-of-a-mirror), cycle-safe.
     */
    public function invalidate(int $categoryId, int $storeId): array
    {
        $cleared = [];
        $visited = [];
        $queue = [$categoryId => null];

        // Every embedded filter can have both parents and mirrors, including a mirror's parents.
        while ($queue !== []) {
            $id = array_key_first($queue);
            $rule = $queue[$id];
            unset($queue[$id]);
            if (isset($visited[$id])) {
                continue;
            }
            $visited[$id] = true;
            $rule ??= $this->ruleRepository->findByCategoryAndStore($id, $storeId);
            if ($rule !== null && $rule->getCompiledFilterCache() !== null) {
                $rule->setCompiledFilterCache(null);
                $this->ruleRepository->save($rule);
                $cleared[] = $id;
            }

            foreach ($this->getAncestorIds($id) as $ancestor) {
                $queue[$ancestor] ??= null;
            }
            foreach ($this->ruleRepository->findRulesByVirtualCategoryRootId($id, $storeId) as $mirror) {
                $queue[$mirror->getCategoryId()] = $mirror;
            }
        }

        $context = $this->cacheContextFactory->create();
        $context->registerEntities(Category::CACHE_TAG, array_keys($visited));
        $this->events->dispatch('clean_cache_by_tags', ['object' => $context]);

        return $cleared;
    }

    /**
     * @return int[]
     */
    private function getAncestorIds(int $categoryId): array
    {
        try {
            $category = $this->categoryRepository->get($categoryId);
        } catch (NoSuchEntityException) {
            // Deletions can still have mirrors. The observer supplies the previous parent separately.
            return [];
        }
        $pathIds = array_map('intval', explode('/', (string) $category->getPath()));

        // Drop the category itself (last path segment) and the root/store-root placeholders (id <= 1)
        array_pop($pathIds);

        return array_values(array_filter($pathIds, fn(int $id): bool => $id > 1));
    }
}
