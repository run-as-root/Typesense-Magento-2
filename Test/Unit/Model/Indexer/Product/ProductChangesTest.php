<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Product;

use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;

final class ProductChangesTest extends TestCase
{
    public static function modes(): array
    {
        return [
            'both on save, forwarded by price' => [false, [7, 9], [7, 9]],
            'only price scheduled' => [false, [], [7, 9]],
            'only typesense scheduled' => [true, [], []],
            'both scheduled' => [true, [], []],
            'non-price change on save' => [false, [], [7, 9]],
            'partially forwarded bulk edit' => [false, [9], [9, 7]],
        ];
    }

    /** @dataProvider modes */
    #[DataProvider('modes')]
    public function test_coalesces_forwarded_and_missing_updates(bool $scheduled, array $forwarded, array $expected): void
    {
        $product = $this->createMock(IndexerInterface::class);
        $product->method('isScheduled')->willReturn($scheduled);
        $product->expects($expected ? self::once() : self::never())->method('reindexList')->with($expected);
        $registry = $this->createStub(IndexerRegistry::class);
        $registry->method('get')->willReturn($product);
        $changes = new ProductChanges($registry, new NullLogger());
        $changes->withSaveFallback([7, 7, 9], static fn () => $changes->defer($forwarded));
    }

    public function test_changes_outside_the_view_still_dispatch_for_a_scheduled_product_index(): void
    {
        $index = $this->createMock(IndexerInterface::class);
        $index->method('isScheduled')->willReturn(true);
        $index->expects(self::once())->method('reindexList')->with([7, 9]);
        $registry = $this->createStub(IndexerRegistry::class);
        $registry->method('get')->willReturn($index);
        $changes = new ProductChanges($registry, new NullLogger());
        $changes->refresh([0, -1]);
        $changes->refresh([0, 7, 7, 9]);
    }

    public function test_nested_and_failed_writes_do_not_suppress_later_updates_in_a_worker(): void
    {
        $index = $this->createMock(IndexerInterface::class);
        $index->method('isScheduled')->willReturn(false);
        $index->expects(self::exactly(2))->method('reindexList')->with([5]);
        $registry = $this->createStub(IndexerRegistry::class);
        $registry->method('get')->willReturn($index);
        $changes = new ProductChanges($registry, new NullLogger());
        $changes->batch(static function () use ($changes): void {
            $changes->withSaveFallback([5], static fn () => $changes->defer([5]));
            self::assertTrue($changes->defer([5]));
        });
        try {
            $changes->withSaveFallback([5], static fn () => throw new \RuntimeException('Write failed'));
            self::fail('A failed write must propagate.');
        } catch (\RuntimeException $error) {
            self::assertSame('Write failed', $error->getMessage());
        }
        $changes->withSaveFallback([5], static fn () => null);
    }

    public function test_committed_changes_are_recovered_on_the_next_invalid_index_run(): void
    {
        $index = $this->createMock(IndexerInterface::class);
        $index->method('reindexList')->willThrowException(new \RuntimeException('offline'));
        $index->expects(self::once())->method('invalidate');
        $registry = $this->createStub(IndexerRegistry::class);
        $registry->method('get')->willReturn($index);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        (new ProductChanges($registry, $logger))->refresh([5]);
    }
}
