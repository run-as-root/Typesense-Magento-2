<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Console\Command;

use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\CollectionManagerInterface;
use RunAsRoot\TypeSense\Console\Command\CollectionDeleteCommand;
use RunAsRoot\TypeSense\Model\Collection\EntityCollectionPurger;
use RunAsRoot\TypeSense\Model\Indexer\EntityIndexerPool;
use RunAsRoot\TypeSense\Model\Indexer\IndexableStoreResolver;
use Magento\Store\Api\Data\StoreInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Typesense\Exceptions\ObjectNotFound;

final class CollectionDeleteCommandTest extends TestCase
{
    private function createCommand(
        ?CollectionManagerInterface $collectionManager = null,
        ?EntityCollectionPurger $purger = null,
        ?IndexableStoreResolver $storeResolver = null,
        ?EntityIndexerPool $indexerPool = null,
    ): CollectionDeleteCommand {
        return new CollectionDeleteCommand(
            $collectionManager ?? $this->createStub(CollectionManagerInterface::class),
            $purger ?? $this->createStub(EntityCollectionPurger::class),
            $storeResolver ?? $this->createStub(IndexableStoreResolver::class),
            $indexerPool ?? $this->createStub(EntityIndexerPool::class),
        );
    }

    public function test_returns_failure_with_warning_when_force_option_is_not_provided(): void
    {
        $collectionManager = $this->createMock(CollectionManagerInterface::class);
        $collectionManager->expects(self::never())->method('deleteCollection');

        $tester = new CommandTester($this->createCommand($collectionManager));
        $exitCode = $tester->execute(['name' => 'products_v1']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('WARNING', $tester->getDisplay());
        self::assertStringContainsString('--force', $tester->getDisplay());
    }

    public function test_deletes_collection_successfully_with_force_option(): void
    {
        $collectionManager = $this->createMock(CollectionManagerInterface::class);
        $collectionManager->expects(self::once())
            ->method('deleteCollection')
            ->with('products_v1');

        $tester = new CommandTester($this->createCommand($collectionManager));
        $exitCode = $tester->execute(['name' => 'products_v1', '--force' => true]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('products_v1', $tester->getDisplay());
        self::assertStringContainsString('deleted successfully', $tester->getDisplay());
    }

    public function test_handles_object_not_found_exception_gracefully(): void
    {
        $collectionManager = $this->createStub(CollectionManagerInterface::class);
        $collectionManager->method('deleteCollection')
            ->willThrowException(new ObjectNotFound('not found'));

        $tester = new CommandTester($this->createCommand($collectionManager));
        $exitCode = $tester->execute(['name' => 'missing_collection', '--force' => true]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('missing_collection', $tester->getDisplay());
        self::assertStringContainsString('not found', $tester->getDisplay());
    }

    public function test_handles_generic_exception_gracefully(): void
    {
        $collectionManager = $this->createStub(CollectionManagerInterface::class);
        $collectionManager->method('deleteCollection')
            ->willThrowException(new \RuntimeException('Unexpected server error'));

        $tester = new CommandTester($this->createCommand($collectionManager));
        $exitCode = $tester->execute(['name' => 'products_v1', '--force' => true]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Unexpected server error', $tester->getDisplay());
    }

    public function test_entity_option_deletes_every_collection_of_a_disabled_entity_type(): void
    {
        $indexerPool = $this->createMock(EntityIndexerPool::class);
        $indexerPool->method('hasIndexer')->with('cms_page')->willReturn(true);
        $storeResolver = $this->createMock(IndexableStoreResolver::class);
        $storeResolver->method('getStores')->with('cms_page')->willReturn([]);

        $purger = $this->createMock(EntityCollectionPurger::class);
        $purger->expects(self::once())
            ->method('purge')
            ->with('cms_page')
            ->willReturn(['prinz_cms_page_de (alias)', 'prinz_cms_page_de_v3']);
        $collectionManager = $this->createMock(CollectionManagerInterface::class);
        $collectionManager->expects(self::never())->method('deleteCollection');

        $command = $this->createCommand($collectionManager, $purger, $storeResolver, $indexerPool);
        $tester = new CommandTester($command);
        $exitCode = $tester->execute(['--entity' => 'cms_page', '--force' => true]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('prinz_cms_page_de_v3', $tester->getDisplay());
    }

    public function test_entity_option_deletes_the_collections_of_a_retired_entity_type(): void
    {
        $indexerPool = $this->createStub(EntityIndexerPool::class);
        $indexerPool->method('hasIndexer')->willReturn(false);
        $storeResolver = $this->createMock(IndexableStoreResolver::class);
        $storeResolver->expects(self::never())->method('getStores');

        $purger = $this->createMock(EntityCollectionPurger::class);
        $purger->expects(self::once())
            ->method('purge')
            ->with('customer')
            ->willReturn(['prinz_customer_de (alias)', 'prinz_customer_de_v3']);

        $command = $this->createCommand(
            purger: $purger,
            storeResolver: $storeResolver,
            indexerPool: $indexerPool,
        );
        $tester = new CommandTester($command);
        $exitCode = $tester->execute(['--entity' => 'customer', '--force' => true]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('prinz_customer_de_v3', $tester->getDisplay());
    }

    public function test_entity_option_refuses_an_entity_type_that_is_still_indexed(): void
    {
        $indexerPool = $this->createStub(EntityIndexerPool::class);
        $indexerPool->method('hasIndexer')->willReturn(true);
        $storeResolver = $this->createStub(IndexableStoreResolver::class);
        $storeResolver->method('getStores')->willReturn([$this->createStub(StoreInterface::class)]);

        $purger = $this->createMock(EntityCollectionPurger::class);
        $purger->expects(self::never())->method('purge');

        $command = $this->createCommand(
            purger: $purger,
            storeResolver: $storeResolver,
            indexerPool: $indexerPool,
        );
        $tester = new CommandTester($command);
        $exitCode = $tester->execute(['--entity' => 'product', '--force' => true]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('run_as_root_typesense/indexing/product_enabled', $tester->getDisplay());
    }

    public function test_entity_option_rejects_an_unknown_entity_type(): void
    {
        $indexerPool = $this->createStub(EntityIndexerPool::class);
        $indexerPool->method('hasIndexer')->willReturn(false);

        $purger = $this->createMock(EntityCollectionPurger::class);
        $purger->expects(self::never())->method('purge');

        $tester = new CommandTester($this->createCommand(purger: $purger, indexerPool: $indexerPool));
        $exitCode = $tester->execute(['--entity' => 'nope', '--force' => true]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Unknown entity type', $tester->getDisplay());
    }

    public function test_entity_option_requires_force(): void
    {
        $indexerPool = $this->createStub(EntityIndexerPool::class);
        $indexerPool->method('hasIndexer')->willReturn(true);

        $purger = $this->createMock(EntityCollectionPurger::class);
        $purger->expects(self::never())->method('purge');

        $tester = new CommandTester($this->createCommand(purger: $purger, indexerPool: $indexerPool));
        $exitCode = $tester->execute(['--entity' => 'customer']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('--force', $tester->getDisplay());
    }

    public function test_requires_a_name_or_an_entity_type(): void
    {
        $tester = new CommandTester($this->createCommand());
        $exitCode = $tester->execute(['--force' => true]);

        self::assertSame(1, $exitCode);
    }
}
