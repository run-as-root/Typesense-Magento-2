<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

use Magento\Customer\Api\Data\GroupInterface;

/** Magento reads the group from the session for catalog rules and from a retriever for tier prices. */
class PublicPriceContext
{
    private int $depth = 0;

    public function asGuest(callable $read): float
    {
        ++$this->depth;
        try {
            return $read();
        } finally {
            --$this->depth;
        }
    }

    /** Override only the lookup during price calculation. Never write to the shopper's session. */
    public function afterGetCustomerGroupId(object $subject, mixed $result): mixed
    {
        return $this->depth > 0 ? GroupInterface::NOT_LOGGED_IN_ID : $result;
    }
}
