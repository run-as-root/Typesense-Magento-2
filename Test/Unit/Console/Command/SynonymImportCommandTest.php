<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Console\Command;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Console\Command\SynonymImportCommand;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Synonym\CollectionSynonymImporter;
use Symfony\Component\Console\Tester\CommandTester;
use Typesense\Exceptions\ObjectNotFound;

final class SynonymImportCommandTest extends TestCase
{
    private CollectionSynonymImporter&Stub $importer;
    private CommandTester $tester;

    private function setUpFixture(
        (StoreRepositoryInterface&Stub)|null $storeRepository = null,
        (CollectionSynonymImporter&Stub)|null $importer = null,
    ): void {
        $storeRepository ??= $this->createStub(StoreRepositoryInterface::class);
        $storeRepository->method('getList')->willReturn([
            $this->store(0, 'admin', true),
            $this->store(3, 'de', true),
            $this->store(4, 'at', true),
            $this->store(5, 'ch', false),
        ]);
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('isEnabled')->willReturn(true);
        $nameResolver = $this->createStub(CollectionNameResolverInterface::class);
        $nameResolver->method('resolve')->willReturnCallback(
            static fn (string $entity, string $code): string => sprintf('rar_%s_%s', $entity, $code),
        );
        $this->importer = $importer ?? $this->createStub(CollectionSynonymImporter::class);

        $this->tester = new CommandTester(new SynonymImportCommand(
            $storeRepository,
            $config,
            $nameResolver,
            $this->importer,
            $this->createStub(LoggerInterface::class),
        ));
    }

    public function test_pattern_without_store_placeholder_is_rejected(): void
    {
        $importer = $this->createMock(CollectionSynonymImporter::class);
        $this->setUpFixture(importer: $importer);

        $importer->expects(self::never())->method('import');

        $exitCode = $this->tester->execute(['--source' => 'shop-products']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('{store}', $this->tester->getDisplay());
    }

    public function test_unknown_entity_is_rejected(): void
    {
        $importer = $this->createMock(CollectionSynonymImporter::class);
        $this->setUpFixture(importer: $importer);

        $importer->expects(self::never())->method('import');

        $exitCode = $this->tester->execute(['--source' => 'shop_{store}-products', '--entity' => 'cms_page']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('--entity must be one of: product, category', $this->tester->getDisplay());
    }

    public function test_each_enabled_store_imports_into_its_alias(): void
    {
        $importer = $this->createMock(CollectionSynonymImporter::class);
        $this->setUpFixture(importer: $importer);

        $calls = [];
        $importer->expects(self::exactly(2))
            ->method('import')
            ->willReturnCallback(static function (string $source, string $alias, bool $dryRun) use (&$calls): array {
                $calls[] = [$source, $alias, $dryRun];

                return ['created' => 2, 'updated' => 1, 'unchanged' => 3, 'failed' => 0];
            });

        $exitCode = $this->tester->execute(['--source' => 'shop_{store}-products']);

        self::assertSame(0, $exitCode);
        self::assertSame(
            [
                ['shop_de-products', 'rar_product_de', false],
                ['shop_at-products', 'rar_product_at', false],
            ],
            $calls,
        );
        self::assertStringContainsString('de: 2 created, 1 updated, 3 unchanged, 0 failed', $this->tester->getDisplay());
    }

    public function test_unknown_store_fails(): void
    {
        $storeRepository = $this->createMock(StoreRepositoryInterface::class);
        $importer = $this->createMock(CollectionSynonymImporter::class);
        $this->setUpFixture(storeRepository: $storeRepository, importer: $importer);

        $storeRepository->method('get')->with('xx')->willThrowException(new NoSuchEntityException(__('missing')));
        $importer->expects(self::never())->method('import');

        $exitCode = $this->tester->execute(['--source' => 'shop_{store}-products', '--store' => 'xx']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Unknown store "xx"', $this->tester->getDisplay());
    }

    public function test_missing_source_collection_warns_and_continues(): void
    {
        $this->setUpFixture();

        $this->importer->method('import')->willReturnCallback(
            static fn (string $source): array => $source === 'shop_de-products'
                ? throw new ObjectNotFound('not found')
                : ['created' => 1, 'updated' => 0, 'unchanged' => 0, 'failed' => 0],
        );

        $exitCode = $this->tester->execute(['--source' => 'shop_{store}-products']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('de: source collection shop_de-products not found', $this->tester->getDisplay());
        self::assertStringContainsString('at: 1 created', $this->tester->getDisplay());
    }

    public function test_no_store_finding_its_source_collection_fails_the_command(): void
    {
        $this->setUpFixture();

        $this->importer->method('import')->willThrowException(new ObjectNotFound('not found'));

        $exitCode = $this->tester->execute(['--source' => 'shop_{store}-productz']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('de: source collection shop_de-productz not found', $this->tester->getDisplay());
        self::assertStringContainsString('at: source collection shop_at-productz not found', $this->tester->getDisplay());
        self::assertStringContainsString('No store found its source collection', $this->tester->getDisplay());
    }

    public function test_failures_set_the_exit_code(): void
    {
        $this->setUpFixture();

        $this->importer->method('import')->willReturnCallback(
            static fn (string $source): array => $source === 'shop_de-products'
                ? throw new \RuntimeException('boom')
                : ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 1],
        );

        $exitCode = $this->tester->execute(['--source' => 'shop_{store}-products']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('de: boom', $this->tester->getDisplay());
    }

    public function test_dry_run_is_marked(): void
    {
        $storeRepository = $this->createMock(StoreRepositoryInterface::class);
        $importer = $this->createMock(CollectionSynonymImporter::class);
        $this->setUpFixture(storeRepository: $storeRepository, importer: $importer);

        $importer->expects(self::once())
            ->method('import')
            ->with('shop_de-products', 'rar_product_de', true)
            ->willReturn(['created' => 1, 'updated' => 0, 'unchanged' => 0, 'failed' => 0]);
        $storeRepository->method('get')->with('de')->willReturn($this->store(3, 'de', true));

        $this->tester->execute(['--source' => 'shop_{store}-products', '--store' => 'de', '--dry-run' => true]);

        self::assertStringContainsString('(dry run)', $this->tester->getDisplay());
    }

    private function store(int $id, string $code, bool $active): StoreInterface&Stub
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($id);
        $store->method('getCode')->willReturn($code);
        $store->method('getIsActive')->willReturn($active);

        return $store;
    }
}
