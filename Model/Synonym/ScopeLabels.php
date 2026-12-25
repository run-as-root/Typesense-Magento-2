<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Synonym;

use Magento\Store\Model\StoreManagerInterface;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;

class ScopeLabels
{
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
    ) {
    }

    /**
     * @return list<string> names of the websites and store views, IDs for deleted ones
     */
    public function getLabels(SharedSynonymInterface $synonym): array
    {
        $scopes = $synonym->getScopes();
        if (isset($scopes[SharedSynonymInterface::SCOPE_DEFAULT])) {
            return [(string) __('All Store Views')];
        }

        $websites = $this->storeManager->getWebsites();
        $stores = $this->storeManager->getStores();
        $labels = [];
        foreach ($scopes[SharedSynonymInterface::SCOPE_WEBSITES] ?? [] as $websiteId) {
            $labels[] = isset($websites[$websiteId])
                ? (string) __('Website: %1', $websites[$websiteId]->getName())
                : (string) __('Deleted website (ID %1)', $websiteId);
        }
        foreach ($scopes[SharedSynonymInterface::SCOPE_STORES] ?? [] as $storeId) {
            $labels[] = isset($stores[$storeId])
                ? sprintf('%s / %s', $stores[$storeId]->getWebsite()->getName(), $stores[$storeId]->getName())
                : (string) __('Deleted store view (ID %1)', $storeId);
        }

        return $labels;
    }
}
