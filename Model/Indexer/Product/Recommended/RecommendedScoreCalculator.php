<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product\Recommended;

use Magento\Catalog\Model\Product;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;

class RecommendedScoreCalculator
{
    private const int MAX_SCORE = 10000;

    /** @param array<string, RecommendedSignalInterface> $signals */
    public function __construct(
        private readonly TypeSenseConfigInterface $config,
        private readonly LoggerInterface $logger,
        private readonly array $signals = [],
    ) {
    }

    /**
     * The weighted average of the signals scaled to 0..10000, or null when no signal has a weight.
     *
     * @param array<string, mixed> $document
     */
    public function calculate(Product $product, array $document, int $storeId): ?int
    {
        $totalWeight = 0.0;
        $weightedSum = 0.0;
        foreach ($this->signals as $code => $signal) {
            $weight = $this->config->getRecommendedSignalWeight((string) $code, $storeId);
            if ($weight <= 0.0) {
                continue;
            }

            $totalWeight += $weight;
            $weightedSum += $weight * $this->getValue((string) $code, $signal, $product, $document, $storeId);
        }

        if ($totalWeight <= 0.0) {
            return null;
        }

        return (int) round(self::MAX_SCORE * $weightedSum / $totalWeight);
    }

    /** @param array<string, mixed> $document */
    private function getValue(
        string $code,
        RecommendedSignalInterface $signal,
        Product $product,
        array $document,
        int $storeId,
    ): float {
        try {
            return max(0.0, min(1.0, $signal->getValue($product, $document, $storeId)));
        } catch (\Throwable $exception) {
            $this->logger->warning(sprintf(
                'Typesense recommended signal "%s" failed for product %d and counts as 0: %s',
                $code,
                (int) $product->getId(),
                $exception->getMessage(),
            ));

            return 0.0;
        }
    }
}
