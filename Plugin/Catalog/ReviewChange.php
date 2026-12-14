<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Plugin\Catalog;

use Magento\Framework\Model\AbstractModel;
use Magento\Review\Model\ResourceModel\Review;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;
use RunAsRoot\TypeSense\Model\Indexer\Product\ReviewRefreshIds;

class ReviewChange
{
    public function __construct(
        private readonly ProductChanges $changes,
        private readonly ReviewRefreshIds $refreshIds,
    ) {
    }

    public function afterAggregate(Review $subject, mixed $result, AbstractModel $object): mixed
    {
        $id = (int) $object->getData('entity_pk_value');
        if ($id > 0 && (int) $object->getData('entity_id') === 1) {
            $this->changes->refresh($this->refreshIds->forProduct($id));
        }
        return $result;
    }
}
