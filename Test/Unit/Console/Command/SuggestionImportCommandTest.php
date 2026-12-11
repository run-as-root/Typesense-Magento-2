<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Console\Command;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;
use RunAsRoot\TypeSense\Console\Command\SuggestionImportCommand;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Suggestion\AnalyticsQueryKey;
use RunAsRoot\TypeSense\Model\Suggestion\SuggestionCollectionProvisioner;
use RunAsRoot\TypeSense\Model\Suggestion\SuggestionPruner;
use RunAsRoot\TypeSense\Model\Suggestion\SuggestionSeeder;
use Symfony\Component\Console\Tester\CommandTester;
use Typesense\Client;
use Typesense\Collection;
use Typesense\Collections;
use Typesense\Documents;
use Typesense\Exceptions\ObjectNotFound;

final class SuggestionImportCommandTest extends TestCase
{
    private StoreRepositoryInterface&MockObject $storeRepository;
    private TypeSenseConfigInterface&MockObject $config;
    private Documents&MockObject $sourceDocuments;
    private SuggestionCollectionProvisioner&MockObject $provisioner;
    private SuggestionSeeder&MockObject $seeder;
    private SuggestionPruner&MockObject $pruner;
    private TypeSenseClientFactoryInterface&MockObject $clientFactory;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->storeRepository = $this->createMock(StoreRepositoryInterface::class);
        $this->storeRepository->method('getList')->willReturn([
            $this->store(0, 'admin', true),
            $this->store(3, 'de', true),
            $this->store(4, 'at', true),
            $this->store(5, 'ch', false),
        ]);
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getSuggestionLimit')->willReturn(2);
        $this->config->method('isSuggestionIndexingEnabled')->willReturnCallback(
            static fn (?int $storeId): bool => $storeId !== 4,
        );

        $this->sourceDocuments = $this->createMock(Documents::class);
        $collection = $this->createMock(Collection::class);
        $collection->documents = $this->sourceDocuments;
        $collections = $this->createMock(Collections::class);
        $collections->method('offsetGet')->willReturnCallback(
            static function (string $name) use ($collection): Collection {
                self::assertSame('shop_de-suggestions', $name);

                return $collection;
            },
        );
        $client = $this->createMock(Client::class);
        $client->collections = $collections;
        $clientFactory = $this->createMock(TypeSenseClientFactoryInterface::class);
        $clientFactory->method('create')->with(3)->willReturn($client);

        $this->provisioner = $this->createMock(SuggestionCollectionProvisioner::class);
        $this->seeder = $this->createMock(SuggestionSeeder::class);
        $this->pruner = $this->createMock(SuggestionPruner::class);
        $this->pruner->method('prune')->willReturn(['checked' => 12, 'valid' => 9, 'invalid' => 2, 'deleted' => 1]);

        $this->clientFactory = $clientFactory;
        $this->tester = $this->testerWith($this->pruner);
    }

    private function testerWith(SuggestionPruner $pruner): CommandTester
    {
        return new CommandTester(new SuggestionImportCommand(
            $this->storeRepository,
            $this->config,
            $this->clientFactory,
            new AnalyticsQueryKey(),
            $this->provisioner,
            $this->seeder,
            $pruner,
        ));
    }

    public function test_imports_source_suggestions_then_prunes(): void
    {
        $this->sourceDocuments->expects(self::once())
            ->method('export')
            ->with(['include_fields' => 'q,count'])
            ->willReturn(implode("\n", [
                '{"q":"birne","count":42}',
                '',
                '{"q":"gin","count":7}',
                '{"q":"rum","count":30}',
                '',
            ]));

        $calls = [];
        $this->provisioner->expects(self::once())->method('ensure')->with(3, 'de')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'ensure';

                return true;
            },
        );
        $this->seeder->expects(self::once())->method('seedRows')->willReturnCallback(
            static function (int $storeId, string $storeCode, iterable $rows) use (&$calls): array {
                $calls[] = ['seedRows', $storeId, $storeCode, [...$rows]];

                return ['total' => 2, 'imported' => 1, 'existing' => 1, 'failed' => 0];
            },
        );
        $this->pruner->expects(self::once())->method('prune')->with(3, 'de')->willReturnCallback(
            static function () use (&$calls): array {
                $calls[] = 'prune';

                return ['checked' => 12, 'valid' => 9, 'invalid' => 2, 'deleted' => 1];
            },
        );

        $exitCode = $this->tester->execute(['--source' => 'shop_{store}-suggestions']);

        self::assertSame(0, $exitCode);
        self::assertSame(
            [
                'ensure',
                [
                    'seedRows',
                    3,
                    'de',
                    [['query' => 'birne', 'popularity' => 42], ['query' => 'rum', 'popularity' => 30]],
                ],
                'prune',
            ],
            $calls,
        );
        self::assertStringContainsString(
            'de: 1 imported, 1 already present, 0 failed; pruned: 9 shown, 2 without results, 1 deleted',
            $this->tester->getDisplay(),
        );
    }

    public function test_lines_that_are_not_suggestions_are_skipped_and_a_missing_count_is_zero(): void
    {
        $this->storeRepository->method('get')->with('de')->willReturn($this->store(3, 'de', true));
        $this->sourceDocuments->method('export')->willReturn(implode("\n", [
            'not json',
            '[1,2]',
            '"text"',
            '{"count":9}',
            '{"q":5,"count":9}',
            '{"q":"gin","count":"many"}',
            '{"q":"rum"}',
            '{"q":"birne","count":"12"}',
        ]));

        $rows = [];
        $this->seeder->method('seedRows')->willReturnCallback(
            static function (int $storeId, string $storeCode, iterable $received) use (&$rows): array {
                $rows = [...$received];

                return ['total' => 0, 'imported' => 0, 'existing' => 0, 'failed' => 0];
            },
        );

        $this->tester->execute(['--source' => 'shop_{store}-suggestions', '--store' => 'de']);

        self::assertSame(
            [['query' => 'birne', 'popularity' => 12], ['query' => 'gin', 'popularity' => 0]],
            $rows,
        );
    }

    public function test_suggestions_disabled_store_is_skipped(): void
    {
        $this->sourceDocuments->method('export')->willReturn('');
        $this->seeder->method('seedRows')->willReturn(['total' => 0, 'imported' => 0, 'existing' => 0, 'failed' => 0]);
        $this->provisioner->expects(self::once())->method('ensure')->with(3, 'de');

        $exitCode = $this->tester->execute(['--source' => 'shop_{store}-suggestions']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('at: suggestions disabled, skipped', $this->tester->getDisplay());
    }

    public function test_failed_documents_make_the_command_fail(): void
    {
        $this->sourceDocuments->method('export')->willReturn('{"q":"birne","count":42}');
        $this->seeder->method('seedRows')->willReturn(['total' => 1, 'imported' => 0, 'existing' => 0, 'failed' => 1]);

        self::assertSame(1, $this->tester->execute(['--source' => 'shop_{store}-suggestions']));
    }

    public function test_a_missing_source_collection_is_skipped_with_a_warning(): void
    {
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getSuggestionLimit')->willReturn(2);
        $this->config->method('isSuggestionIndexingEnabled')->willReturn(true);
        $this->sourceDocuments->method('export')->willThrowException(new ObjectNotFound('Not Found'));
        $atDocuments = $this->createMock(Documents::class);
        $atDocuments->method('export')->willReturn('{"q":"birne","count":42}');
        $this->clientFactory = $this->clientFactoryWithSources([
            'shop_de-suggestions' => $this->sourceDocuments,
            'shop_at-suggestions' => $atDocuments,
        ]);
        $this->seeder->expects(self::once())->method('seedRows')->with(4, 'at')
            ->willReturn(['total' => 1, 'imported' => 1, 'existing' => 0, 'failed' => 0]);
        $tester = $this->testerWith($this->pruner);

        $exitCode = $tester->execute(['--source' => 'shop_{store}-suggestions']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString(
            'de: source collection shop_de-suggestions not found, skipped',
            $tester->getDisplay(),
        );
        self::assertStringContainsString('at: 1 imported', $tester->getDisplay());
    }

    public function test_no_store_finding_its_source_collection_fails_the_command(): void
    {
        $this->sourceDocuments->method('export')->willThrowException(new ObjectNotFound('Not Found'));

        $this->seeder->expects(self::never())->method('seedRows');
        $this->pruner->expects(self::never())->method('prune');

        $exitCode = $this->tester->execute(['--source' => 'shop_{store}-suggestions']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString(
            'de: source collection shop_de-suggestions not found, skipped',
            $this->tester->getDisplay(),
        );
        self::assertStringContainsString('No store found its source collection', $this->tester->getDisplay());
    }

    public function test_a_missing_collection_while_pruning_fails_the_command(): void
    {
        $this->sourceDocuments->method('export')->willReturn('{"q":"birne","count":42}');
        $this->seeder->method('seedRows')->willReturn(['total' => 1, 'imported' => 1, 'existing' => 0, 'failed' => 0]);
        $this->pruner = $this->createMock(SuggestionPruner::class);
        $this->pruner->method('prune')->willThrowException(new ObjectNotFound('Not Found'));
        $this->tester = $this->testerWith($this->pruner);

        self::assertSame(1, $this->tester->execute(['--source' => 'shop_{store}-suggestions']));
        self::assertStringNotContainsString('source collection', $this->tester->getDisplay());
        self::assertStringContainsString('de: Not Found', $this->tester->getDisplay());
    }

    public function test_source_documents_normalizing_to_the_same_term_are_merged_before_the_cut(): void
    {
        $this->storeRepository->method('get')->with('de')->willReturn($this->store(3, 'de', true));
        $this->sourceDocuments->method('export')->willReturn(implode("\n", [
            '{"q":"Birne","count":20}',
            '{"q":"gin","count":30}',
            '{"q":" birne ","count":20}',
            '{"q":"rum","count":25}',
        ]));

        $rows = [];
        $this->seeder->method('seedRows')->willReturnCallback(
            static function (int $storeId, string $storeCode, iterable $received) use (&$rows): array {
                $rows = [...$received];

                return ['total' => 0, 'imported' => 0, 'existing' => 0, 'failed' => 0];
            },
        );

        $this->tester->execute(['--source' => 'shop_{store}-suggestions', '--store' => 'de']);

        self::assertSame(
            [['query' => 'birne', 'popularity' => 40], ['query' => 'gin', 'popularity' => 30]],
            $rows,
        );
    }

    public function test_another_failure_is_reported_and_fails_the_command(): void
    {
        $this->sourceDocuments->method('export')->willThrowException(new \RuntimeException('Typesense unreachable'));

        self::assertSame(1, $this->tester->execute(['--source' => 'shop_{store}-suggestions']));
        self::assertStringContainsString('de: Typesense unreachable', $this->tester->getDisplay());
    }

    public function test_source_without_store_placeholder_fails_before_any_work(): void
    {
        $this->sourceDocuments->expects(self::never())->method('export');
        $this->provisioner->expects(self::never())->method('ensure');

        self::assertSame(1, $this->tester->execute(['--source' => 'shop-suggestions']));
        self::assertStringContainsString('--source must contain {store}', $this->tester->getDisplay());
    }

    public function test_unknown_store_fails(): void
    {
        $this->storeRepository->method('get')->willThrowException(new NoSuchEntityException());

        $this->seeder->expects(self::never())->method('seedRows');

        self::assertSame(1, $this->tester->execute(['--source' => 'shop_{store}-suggestions', '--store' => 'xx']));
        self::assertStringContainsString('Unknown store "xx"', $this->tester->getDisplay());
    }

    /** @param array<string, Documents> $documentsBySource */
    private function clientFactoryWithSources(array $documentsBySource): TypeSenseClientFactoryInterface&MockObject
    {
        $collections = $this->createMock(Collections::class);
        $collections->method('offsetGet')->willReturnCallback(
            function (string $name) use ($documentsBySource): Collection {
                $collection = $this->createMock(Collection::class);
                $collection->documents = $documentsBySource[$name];

                return $collection;
            },
        );
        $client = $this->createMock(Client::class);
        $client->collections = $collections;
        $clientFactory = $this->createMock(TypeSenseClientFactoryInterface::class);
        $clientFactory->method('create')->willReturn($client);

        return $clientFactory;
    }

    private function store(int $id, string $code, bool $active): StoreInterface&MockObject
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn($id);
        $store->method('getCode')->willReturn($code);
        $store->method('getIsActive')->willReturn($active);

        return $store;
    }
}
