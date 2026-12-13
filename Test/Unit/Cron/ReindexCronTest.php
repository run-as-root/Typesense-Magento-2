<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Cron;

use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\IndexerOrchestratorInterface;
use RunAsRoot\TypeSense\Cron\ReindexCron;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;

final class ReindexCronTest extends TestCase
{
    private TypeSenseConfigInterface&Stub $config;
    private StoreRepositoryInterface&Stub $storeRepository;

    protected function setUp(): void
    {
        $this->config = $this->createStub(TypeSenseConfigInterface::class);
        $this->storeRepository = $this->createStub(StoreRepositoryInterface::class);
        $this->storeRepository->method('getList')->willReturn([]);
    }

    private function createCron(
        IndexerOrchestratorInterface $orchestrator,
        ?LoggerInterface $logger = null,
    ): ReindexCron {
        return new ReindexCron(
            $this->config,
            $orchestrator,
            $logger ?? $this->createStub(LoggerInterface::class),
            $this->storeRepository,
        );
    }

    public function test_execute_calls_reindex_all_when_enabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isCronEnabled')->willReturn(true);

        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::once())->method('reindexAll');

        $this->createCron($orchestrator)->execute();
    }

    public function test_execute_does_nothing_when_module_disabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);
        $this->config->method('isCronEnabled')->willReturn(true);

        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::never())->method('reindexAll');
        $orchestrator->expects(self::never())->method('reindex');

        $this->createCron($orchestrator)->execute();
    }

    public function test_execute_does_nothing_when_cron_disabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isCronEnabled')->willReturn(false);

        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $orchestrator->expects(self::never())->method('reindexAll');
        $orchestrator->expects(self::never())->method('reindex');

        $this->createCron($orchestrator)->execute();
    }

    public function test_execute_logs_error_on_exception(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isCronEnabled')->willReturn(true);

        $orchestrator = $this->createStub(IndexerOrchestratorInterface::class);
        $orchestrator->method('reindexAll')
            ->willThrowException(new \RuntimeException('Connection refused'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(self::stringContains('Connection refused'));

        $this->createCron($orchestrator, $logger)->execute();
    }

    public function test_execute_runs_when_only_a_store_has_typesense_and_cron_enabled(): void
    {
        $logger = $this->createStub(LoggerInterface::class);
        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $repository = $this->createStub(StoreRepositoryInterface::class);
        $repository->method('getList')->willReturn([$this->store(0, 'admin'), $this->store(2, 'de')]);
        $cron = new ReindexCron($this->config, $orchestrator, $logger, $repository);

        $this->config->method('isEnabled')->willReturnCallback(static fn (?int $id = null): bool => $id === 2);
        $this->config->method('isCronEnabled')->willReturnCallback(static fn (?int $id = null): bool => $id === 2);

        $orchestrator->expects(self::once())->method('reindexAll');

        $cron->execute();
    }

    public function test_execute_does_nothing_when_no_store_has_both_enabled(): void
    {
        $logger = $this->createStub(LoggerInterface::class);
        $orchestrator = $this->createMock(IndexerOrchestratorInterface::class);
        $repository = $this->createStub(StoreRepositoryInterface::class);
        $repository->method('getList')->willReturn([$this->store(1, 'en'), $this->store(2, 'de')]);
        $cron = new ReindexCron($this->config, $orchestrator, $logger, $repository);

        $this->config->method('isEnabled')->willReturnCallback(static fn (?int $id = null): bool => $id === 1);
        $this->config->method('isCronEnabled')->willReturnCallback(static fn (?int $id = null): bool => $id === 2);

        $orchestrator->expects(self::never())->method('reindexAll');

        $cron->execute();
    }

    private function store(int $id, string $code): StoreInterface&Stub
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($id);
        $store->method('getCode')->willReturn($code);

        return $store;
    }
}
