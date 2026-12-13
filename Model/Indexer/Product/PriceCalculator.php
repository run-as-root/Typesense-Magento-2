<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Pricing\Price\FinalPrice;
use Magento\Catalog\Pricing\Price\RegularPrice;
use RunAsRoot\TypeSense\Model\Listing\CurrencyRate;

class PriceCalculator implements PriceCalculatorInterface
{
    public function __construct(private readonly PublicPriceContext $context)
    {
    }

    public function getFinalPrice(Product $product): float
    {
        return $this->getAmount($product, FinalPrice::PRICE_CODE);
    }

    public function getRegularPrice(Product $product): float
    {
        return $this->getAmount($product, RegularPrice::PRICE_CODE);
    }

    private function getAmount(Product $product, string $priceCode): float
    {
        $amount = $this->context->asGuest(
            static fn (): float => (float) $product->getPriceInfo()->getPrice($priceCode)->getAmount()->getValue(),
        );
        // A realtime update can run inside a request with a non-default currency selected.
        $rate = CurrencyRate::forStore($product->getStore());
        return $rate === 1.0 ? $amount : round($amount / $rate, 2);
    }
}
