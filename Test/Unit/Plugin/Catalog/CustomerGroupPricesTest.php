<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Plugin\Catalog;

use Magento\Customer\Model\Context as CustomerContext;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Http\Context;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Plugin\Catalog\CustomerGroupPrices;

final class CustomerGroupPricesTest extends TestCase
{
    public function test_visibility_follows_the_store_and_current_cache_context_without_overriding_other_rules(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::exactly(4))->method('getValue')
            ->with('run_as_root_typesense/general/hide_prices_for_groups', ScopeInterface::SCOPE_STORE)
            ->willReturn('2,12', '2,12', '2,12', '');
        $context = $this->createMock(Context::class);
        $context->expects(self::exactly(4))->method('getValue')->with(CustomerContext::CONTEXT_GROUP)
            ->willReturn(0, 2, 1, 2);
        $plugin = new CustomerGroupPrices($config, $context);
        $model = new \stdClass();
        self::assertTrue($plugin->afterCanShowPrices($model, true));
        self::assertFalse($plugin->afterCanShowPrices($model, true));
        self::assertTrue($plugin->afterCanShowPrices($model, true));
        self::assertTrue($plugin->afterCanShowPrices($model, true));
        self::assertFalse($plugin->afterCanShowPrices($model, false));
    }
}
