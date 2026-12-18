<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Console\Command;

use Magento\Framework\App\State;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\IndexerOrchestratorInterface;
use RunAsRoot\TypeSense\Console\Command\ReindexCommand;
use RunAsRoot\TypeSense\Model\Indexer\EntityIndexerPool;
use RunAsRoot\TypeSense\Model\Indexer\IndexableStoreResolver;
use RunAsRoot\TypeSense\Model\Indexer\Product\StockIndexerModeCheck;
use Magento\Store\Api\Data\StoreInterface;
use RunAsRoot\TypeSense\Api\EntityIndexerInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class ReindexCommandTest extends TestCase
{
    private State&Stub $appState;
    private IndexableStoreResolver&Stub $storeResolver;
    private StockIndexerModeCheck&Stub $stockIndexerModeCheck;

    protected function setUp(): void
    {
        $this->appState = $this->createStub(State::class);
        $this->storeResolver = $this->createStub(IndexableStoreResolver::class);
        $this->storeResolver->method('getStores')->willReturnCallback(
            fn (string $entityType): array => $entityType === 'customer' ? [] : [$this->createStub(StoreInterface::class)],
        );
        $this->stockIndexerModeCheck = $this->createStub(StockIndexerModeCheck::class);
    }

    private function createCommand(
        IndexerOrchestratorInterface $orchestrator,
        ?EntityIndexerPool $indexerPool = null,
    ): ReindexCommand {
        return new ReindexCommand(
            $orchestrator,
            $indexerPool ?? $this->createStub(EntityIndexerPool::class),
            $this->appState,
            $this->storeResolver,
            $this->stockIndexerModeCheck,
        );
    }

    public function test_reindex_all_is_called_when_no_entity_option(): void
    {
        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::once())
            ->method('reindexAll');

        $orchestrator->expects(self::never())
            ->method('reindex');

        $tester = new CommandTester($this->createCommand($orchestrator));
        $exitCode = $tester->execute([]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Reindexing all entity types', $tester->getDisplay());
    }

    public function test_reindex_specific_entity_when_entity_option_provided(): void
    {
        $indexerPool = $this->createMock(EntityIndexerPool::class);
        $indexerPool->method('hasIndexer')->with('product')->willReturn(true);

        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::once())
            ->method('reindex')
            ->with('product');

        $orchestrator->expects(self::never())
            ->method('reindexAll');

        $tester = new CommandTester($this->createCommand($orchestrator, $indexerPool));
        $exitCode = $tester->execute(['--entity' => 'product']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('product', $tester->getDisplay());
    }

    public function test_invalid_entity_type_outputs_error_and_returns_failure(): void
    {
        $indexerPool = $this->createMock(EntityIndexerPool::class);
        $indexerPool->method('hasIndexer')->with('invalid_entity')->willReturn(false);

        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::never())
            ->method('reindex');

        $orchestrator->expects(self::never())
            ->method('reindexAll');

        $tester = new CommandTester($this->createCommand($orchestrator, $indexerPool));
        $exitCode = $tester->execute(['--entity' => 'invalid_entity']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('invalid_entity', $tester->getDisplay());
        self::assertStringContainsString('Unknown entity type', $tester->getDisplay());
    }

    public function test_exception_during_reindex_outputs_error_and_returns_failure(): void
    {
        $orchestrator = $this->createStub(IndexerOrchestratorInterface::class);
        $orchestrator->method('reindexAll')
            ->willThrowException(new \RuntimeException('Connection failed'));

        $tester = new CommandTester($this->createCommand($orchestrator));
        $exitCode = $tester->execute([]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Connection failed', $tester->getDisplay());
    }

    public function test_disabled_entity_type_is_skipped_with_a_message(): void
    {
        $indexerPool = $this->createMock(EntityIndexerPool::class);
        $indexerPool->method('hasIndexer')->with('customer')->willReturn(true);

        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::never())->method('reindex');
        $orchestrator->expects(self::never())->method('reindexAll');

        $tester = new CommandTester($this->createCommand($orchestrator, $indexerPool));
        $exitCode = $tester->execute(['--entity' => 'customer']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Skipping customer', $tester->getDisplay());
        self::assertStringContainsString('run_as_root_typesense/indexing/customer_enabled', $tester->getDisplay());
    }

    public function test_reindex_all_reports_the_disabled_entity_types(): void
    {
        $indexerPool = $this->createStub(EntityIndexerPool::class);
        $indexerPool->method('getAll')->willReturn([
            'product' => $this->createStub(EntityIndexerInterface::class),
            'customer' => $this->createStub(EntityIndexerInterface::class),
        ]);

        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::once())->method('reindexAll');

        $tester = new CommandTester($this->createCommand($orchestrator, $indexerPool));
        $tester->execute([]);

        self::assertStringContainsString('Skipping customer', $tester->getDisplay());
        self::assertStringNotContainsString('Skipping product', $tester->getDisplay());
    }

    public function test_product_reindex_warns_when_the_stock_indexer_runs_in_a_different_mode(): void
    {
        $this->stockIndexerModeCheck->method('hasDifferentModes')->willReturn(true);
        $indexerPool = $this->createStub(EntityIndexerPool::class);
        $indexerPool->method('hasIndexer')->willReturn(true);

        $tester = new CommandTester(
            $this->createCommand($this->createStub(IndexerOrchestratorInterface::class), $indexerPool),
        );
        $exitCode = $tester->execute(['--entity' => 'product']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('different indexer modes', $tester->getDisplay());
    }

    public function test_reindex_all_warns_when_the_stock_indexer_runs_in_a_different_mode(): void
    {
        $this->stockIndexerModeCheck->method('hasDifferentModes')->willReturn(true);

        $tester = new CommandTester($this->createCommand($this->createStub(IndexerOrchestratorInterface::class)));
        $tester->execute([]);

        self::assertStringContainsString('different indexer modes', $tester->getDisplay());
    }

    public function test_no_warning_when_both_indexers_run_in_the_same_mode(): void
    {
        $this->stockIndexerModeCheck->method('hasDifferentModes')->willReturn(false);

        $tester = new CommandTester($this->createCommand($this->createStub(IndexerOrchestratorInterface::class)));
        $tester->execute([]);

        self::assertStringNotContainsString('different indexer modes', $tester->getDisplay());
    }

    public function test_other_entity_types_do_not_check_the_stock_indexer_mode(): void
    {
        $stockIndexerModeCheck = $this->createMock(StockIndexerModeCheck::class);
        $stockIndexerModeCheck->expects(self::never())->method('hasDifferentModes');
        $this->stockIndexerModeCheck = $stockIndexerModeCheck;
        $indexerPool = $this->createStub(EntityIndexerPool::class);
        $indexerPool->method('hasIndexer')->willReturn(true);

        $tester = new CommandTester(
            $this->createCommand($this->createStub(IndexerOrchestratorInterface::class), $indexerPool),
        );
        $tester->execute(['--entity' => 'category']);

        self::assertStringNotContainsString('different indexer modes', $tester->getDisplay());
    }
}
