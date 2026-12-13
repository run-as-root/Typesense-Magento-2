<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Collection;

use Magento\Store\Api\StoreRepositoryInterface;
use RunAsRoot\TypeSense\Api\AliasManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;

/**
 * Removes every collection of an entity type: the alias of each store view, its versioned collections and a
 * plain collection from before zero-downtime indexing.
 */
class EntityCollectionPurger
{
    public function __construct(
        private readonly StoreRepositoryInterface $storeRepository,
        private readonly CollectionNameResolverInterface $nameResolver,
        private readonly CollectionManagerInterface $collectionManager,
        private readonly AliasManagerInterface $aliasManager,
    ) {
    }

    /**
     * @return list<string> the deleted aliases (suffixed " (alias)") and collections
     */
    public function purge(string $entityType): array
    {
        $deleted = [];
        $stores = $this->storeRepository->getList();
        foreach ($stores as $store) {
            if ($store->getCode() === 'admin') {
                continue;
            }

            $storeId = (int) $store->getId();
            $aliasName = $this->nameResolver->resolve($entityType, $store->getCode(), $storeId);
            try {
                $names = array_column($this->collectionManager->listCollections($storeId), 'name');
                if ($this->aliasManager->aliasExists($aliasName, $storeId)) {
                    $this->aliasManager->deleteAlias($aliasName, $storeId);
                    $deleted[] = $aliasName . ' (alias)';
                }

                $pattern = '/^' . preg_quote($aliasName, '/') . '(_v\d+)?$/D';
                foreach (preg_grep($pattern, $names) ?: [] as $name) {
                    $this->collectionManager->deleteCollection($name, $storeId);
                    $deleted[] = $name;
                }
            } catch (\Throwable $e) {
                throw new \RuntimeException(
                    sprintf('Could not purge %s for store %s.', $entityType, $store->getCode()),
                    0,
                    $e,
                );
            }
        }

        return $deleted;
    }
}
