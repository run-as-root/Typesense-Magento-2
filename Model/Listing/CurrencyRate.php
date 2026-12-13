<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Listing;

use Magento\Store\Model\Store;

/** Prices are indexed in the store's default display currency. Magento quotes rates from the base currency. */
final class CurrencyRate
{
    public static function forStore(Store $store): float
    {
        $default = $store->getDefaultCurrencyCode();
        if ($default === $store->getCurrentCurrencyCode()) {
            return 1.0;
        }

        $indexed = (float) $store->getBaseCurrency()->getRate($default);
        $current = (float) $store->getCurrentCurrencyRate();
        return $indexed > 0 && $current > 0 ? $current / $indexed : 1.0;
    }
}
