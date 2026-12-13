<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Plugin\Catalog;

use Magento\Customer\Model\Context as CustomerContext;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Http\Context;
use Magento\Store\Model\ScopeInterface;

/** Magento varies full-page cache entries by customer group. Never embed a private price in a public hit. */
class CustomerGroupPrices
{
    private const PATH = 'run_as_root_typesense/general/hide_prices_for_groups';

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly Context $context,
    ) {
    }

    public function afterCanShowPrices(object $subject, bool $result): bool
    {
        if (!$result) {
            return false;
        }
        $groups = (string) $this->config->getValue(self::PATH, ScopeInterface::SCOPE_STORE);
        $group = (string) (int) $this->context->getValue(CustomerContext::CONTEXT_GROUP);
        return !in_array($group, explode(',', $groups), true);
    }
}
