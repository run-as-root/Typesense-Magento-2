<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product\Recommended;

use Magento\Catalog\Model\Product;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\Recommended\RecommendedScoreCalculator;
use RunAsRoot\TypeSense\Model\Indexer\Product\Recommended\RecommendedSignalInterface;

final class RecommendedScoreCalculatorTest extends TestCase
{
    private TypeSenseConfigInterface&Stub $config;
    private LoggerInterface $logger;
    private Product&Stub $product;

    protected function setUp(): void
    {
        $this->config = $this->createStub(TypeSenseConfigInterface::class);
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->product = $this->createStub(Product::class);
    }

    public function test_score_is_the_weighted_average_scaled_to_10000(): void
    {
        $this->stubWeights(['new' => 10.0, 'discount' => 20.0]);
        $sut = new RecommendedScoreCalculator($this->config, $this->logger, [
            'new' => $this->signalReturning(1.0),
            'discount' => $this->signalReturning(0.25),
        ]);

        self::assertSame(5000, $sut->calculate($this->product, [], 1));
    }

    public function test_no_score_when_all_weights_are_zero(): void
    {
        $this->stubWeights(['new' => 0.0, 'discount' => 0.0]);
        $sut = new RecommendedScoreCalculator($this->config, $this->logger, [
            'new' => $this->signalReturning(1.0),
            'discount' => $this->signalReturning(1.0),
        ]);

        self::assertNull($sut->calculate($this->product, [], 1));
    }

    public function test_no_score_without_signals(): void
    {
        $sut = new RecommendedScoreCalculator($this->config, $this->logger);

        self::assertNull($sut->calculate($this->product, [], 1));
    }

    public function test_values_are_clamped_to_0_and_1(): void
    {
        $this->stubWeights(['new' => 10.0, 'discount' => 10.0]);
        $sut = new RecommendedScoreCalculator($this->config, $this->logger, [
            'new' => $this->signalReturning(7.0),
            'discount' => $this->signalReturning(-3.0),
        ]);

        self::assertSame(5000, $sut->calculate($this->product, [], 1));
    }

    public function test_throwing_signal_counts_as_zero_and_logs(): void
    {
        $this->stubWeights(['new' => 10.0, 'broken' => 10.0]);
        $broken = $this->createStub(RecommendedSignalInterface::class);
        $broken->method('getValue')->willThrowException(new \RuntimeException('boom'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')
            ->with(self::stringContains('broken'));
        $sut = new RecommendedScoreCalculator($this->config, $logger, [
            'new' => $this->signalReturning(1.0),
            'broken' => $broken,
        ]);

        self::assertSame(5000, $sut->calculate($this->product, [], 1));
    }

    public function test_signal_receives_product_document_and_store(): void
    {
        $this->stubWeights(['new' => 1.0]);
        $document = ['is_new' => true];
        $signal = $this->createMock(RecommendedSignalInterface::class);
        $signal->expects(self::once())->method('getValue')->with($this->product, $document, 4)->willReturn(1.0);
        $sut = new RecommendedScoreCalculator($this->config, $this->logger, ['new' => $signal]);

        self::assertSame(10000, $sut->calculate($this->product, $document, 4));
    }

    /** @param array<string, float> $weights */
    private function stubWeights(array $weights): void
    {
        $this->config->method('getRecommendedSignalWeight')->willReturnCallback(
            static fn (string $code): float => $weights[$code] ?? 0.0,
        );
    }

    private function signalReturning(float $value): RecommendedSignalInterface&Stub
    {
        $signal = $this->createStub(RecommendedSignalInterface::class);
        $signal->method('getValue')->willReturn($value);

        return $signal;
    }
}
