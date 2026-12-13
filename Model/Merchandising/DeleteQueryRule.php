<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Merchandising;

use Magento\Store\Model\StoreManagerInterface;
use RunAsRoot\TypeSense\Api\Data\QueryMerchandisingInterface;
use RunAsRoot\TypeSense\Api\QueryMerchandisingRepositoryInterface;
use RunAsRoot\TypeSense\Model\Curation\QueryMerchandisingSync;

class DeleteQueryRule
{
    public function __construct(
        private readonly QueryMerchandisingRepositoryInterface $repository,
        private readonly QueryMerchandisingSync $sync,
        private readonly StoreManagerInterface $stores,
    ) {
    }

    public function execute(QueryMerchandisingInterface $rule): void
    {
        $storeId = $rule->getStoreId();
        $code = (string) $this->stores->getStore($storeId)->getCode();
        $this->sync->remove((int) $rule->getId(), $storeId, $code);
        $this->repository->delete($rule);
    }
}
