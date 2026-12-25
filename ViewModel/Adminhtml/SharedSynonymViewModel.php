<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\ViewModel\Adminhtml;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\SharedSynonymRepositoryInterface;
use RunAsRoot\TypeSense\Model\ResourceModel\Synonym as SynonymResource;
use RunAsRoot\TypeSense\Model\Synonym\ScopeLabels;
use RunAsRoot\TypeSense\Model\Synonym\SynonymTargetResolver;

class SharedSynonymViewModel implements ArgumentInterface
{
    private const DEFAULT_ENTITY_TYPES = ['product', 'category'];

    public function __construct(
        private readonly SharedSynonymRepositoryInterface $repository,
        private readonly SynonymTargetResolver $targetResolver,
        private readonly ScopeLabels $scopeLabels,
        private readonly StoreManagerInterface $storeManager,
        private readonly SynonymResource $resource,
    ) {
    }

    /**
     * @return SharedSynonymInterface[] all, or those that apply to the store view
     */
    public function getSynonyms(int $storeId): array
    {
        try {
            return $storeId === 0 ? $this->repository->getList() : $this->repository->getByStore($storeId);
        } catch (NoSuchEntityException) {
            return [];
        }
    }

    public function getSynonym(int $id): ?SharedSynonymInterface
    {
        try {
            return $id === 0 ? null : $this->repository->getById($id);
        } catch (NoSuchEntityException) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    public function getScopeLabels(SharedSynonymInterface $synonym): array
    {
        return $this->scopeLabels->getLabels($synonym);
    }

    /**
     * @return array<string, string> label by entity type
     */
    public function getEntityTypes(): array
    {
        $labels = [
            'product' => (string) __('Products'),
            'category' => (string) __('Categories'),
            'cms_page' => (string) __('CMS Pages'),
        ];
        $entityTypes = [];
        $available = $this->targetResolver->getEntityTypes();
        foreach ($available as $entityType) {
            $entityTypes[$entityType] = $labels[$entityType] ?? $entityType;
        }

        return $entityTypes;
    }

    /**
     * @return string[]
     */
    public function getSelectedEntityTypes(?SharedSynonymInterface $synonym): array
    {
        return $synonym === null ? self::DEFAULT_ENTITY_TYPES : $synonym->getEntityTypes();
    }

    /**
     * @return list<string> as posted by the form, "<scope>:<ID>"
     */
    public function getSelectedScopes(?SharedSynonymInterface $synonym): array
    {
        $scopes = $synonym === null ? [SharedSynonymInterface::SCOPE_DEFAULT => [0]] : $synonym->getScopes();
        $values = [];
        foreach ($scopes as $scope => $scopeIds) {
            foreach ($scopeIds as $scopeId) {
                $values[] = $scope . ':' . $scopeId;
            }
        }

        return $values;
    }

    /**
     * @return list<array{id: int, name: string, stores: array<int, string>}>
     */
    public function getWebsites(): array
    {
        $websites = [];
        $allWebsites = $this->storeManager->getWebsites();
        foreach ($allWebsites as $website) {
            $stores = [];
            $websiteStores = $website->getStores();
            foreach ($websiteStores as $store) {
                $stores[(int) $store->getId()] = (string) $store->getName();
            }
            $websites[] = ['id' => (int) $website->getId(), 'name' => (string) $website->getName(), 'stores' => $stores];
        }

        return $websites;
    }

    /**
     * @return array<string, int> number of synonyms by collection alias
     */
    public function getCollectionCounts(): array
    {
        return $this->resource->getCountsByCollection();
    }
}
