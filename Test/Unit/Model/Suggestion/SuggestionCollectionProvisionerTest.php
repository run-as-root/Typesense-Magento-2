<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Suggestion;

use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\AliasManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Suggestion\SuggestionSchemaProvider;
use RunAsRoot\TypeSense\Model\Suggestion\AnalyticsRuleManager;
use RunAsRoot\TypeSense\Model\Suggestion\SuggestionCollectionProvisioner;

final class SuggestionCollectionProvisionerTest extends TestCase
{
    private const SCHEMA = [
        'name' => 'rar_suggestion_de',
        'fields' => [
            ['name' => 'q', 'type' => 'string'],
            ['name' => 'count', 'type' => 'int32'],
            ['name' => 'is_valid', 'type' => 'bool', 'optional' => true],
        ],
    ];

    private CollectionManagerInterface&Stub $collectionManager;
    private AliasManagerInterface&Stub $aliasManager;
    private TypeSenseConfigInterface&Stub $config;
    private SuggestionCollectionProvisioner $sut;

    private function setUpFixture(
        (CollectionManagerInterface&Stub)|null $collectionManager = null,
        (AliasManagerInterface&Stub)|null $aliasManager = null,
        ?AnalyticsRuleManager $ruleManager = null,
    ): void {
        $nameResolver = $this->createStub(CollectionNameResolverInterface::class);
        $nameResolver->method('resolve')->willReturnCallback(
            static fn (string $entityType, string $storeCode, ?int $storeId): string => "rar_{$entityType}_{$storeCode}",
        );
        $this->collectionManager = $collectionManager ?? $this->createStub(CollectionManagerInterface::class);
        $this->aliasManager = $aliasManager ?? $this->createStub(AliasManagerInterface::class);
        $this->config = $this->createMock(TypeSenseConfigInterface::class);
        $this->config->method('getSuggestionLimit')->with(3)->willReturn(1000);

        $this->sut = new SuggestionCollectionProvisioner(
            $nameResolver,
            $this->collectionManager,
            $this->aliasManager,
            new SuggestionSchemaProvider(),
            $ruleManager ?? $this->createStub(AnalyticsRuleManager::class),
            $this->config,
            $this->createStub(LoggerInterface::class),
        );
    }

    public function test_creates_missing_collection_and_points_a_popular_queries_rule_from_the_product_alias_at_it(): void
    {
        $collectionManager = $this->createMock(CollectionManagerInterface::class);
        $ruleManager = $this->createMock(AnalyticsRuleManager::class);
        $this->setUpFixture(collectionManager: $collectionManager, ruleManager: $ruleManager);

        $collectionManager->method('collectionExists')->with('rar_suggestion_de', 3)->willReturn(false);

        $collectionManager->expects(self::once())
            ->method('createCollection')
            ->with('rar_suggestion_de', self::SCHEMA, 3);
        $ruleManager->expects(self::once())
            ->method('ensure')
            ->with(
                'rar_suggestion_de_popular',
                [
                    'type' => 'popular_queries',
                    'params' => [
                        'source' => ['collections' => ['rar_product_de']],
                        'destination' => ['collection' => 'rar_suggestion_de'],
                        'expand_query' => true,
                        'limit' => 1000,
                    ],
                ],
                3,
            );

        self::assertTrue($this->sut->ensure(3, 'de'));
    }

    public function test_existing_collection_keeps_its_documents(): void
    {
        $collectionManager = $this->createMock(CollectionManagerInterface::class);
        $ruleManager = $this->createMock(AnalyticsRuleManager::class);
        $this->setUpFixture(collectionManager: $collectionManager, ruleManager: $ruleManager);

        $collectionManager->method('collectionExists')->willReturn(true);
        $collectionManager->method('getCollection')->willReturn(self::SCHEMA + ['num_documents' => 812]);

        $collectionManager->expects(self::never())->method('deleteCollection');
        $collectionManager->expects(self::never())->method('createCollection');
        $ruleManager->expects(self::once())->method('ensure');

        self::assertFalse($this->sut->ensure(3, 'de'));
    }

    public function test_collection_of_the_former_search_term_export_is_replaced(): void
    {
        $collectionManager = $this->createMock(CollectionManagerInterface::class);
        $this->setUpFixture(collectionManager: $collectionManager);

        $collectionManager->method('collectionExists')->willReturn(true);
        $collectionManager->method('getCollection')->willReturn([
            'name' => 'rar_suggestion_de',
            'fields' => [
                ['name' => 'id', 'type' => 'string'],
                ['name' => 'query', 'type' => 'string'],
                ['name' => 'num_results', 'type' => 'int32'],
                ['name' => 'popularity', 'type' => 'int32'],
            ],
        ]);

        $collectionManager->expects(self::once())->method('deleteCollection')->with('rar_suggestion_de');
        $collectionManager->expects(self::once())->method('createCollection')->with('rar_suggestion_de', self::SCHEMA, 3);

        self::assertTrue($this->sut->ensure(3, 'de'));
    }

    public function test_versioned_collections_behind_a_former_suggestion_alias_are_replaced(): void
    {
        $collectionManager = $this->createMock(CollectionManagerInterface::class);
        $aliasManager = $this->createMock(AliasManagerInterface::class);
        $this->setUpFixture(collectionManager: $collectionManager, aliasManager: $aliasManager);

        $aliasManager->method('aliasExists')->with('rar_suggestion_de')->willReturn(true);
        $collectionManager->method('listCollections')->willReturn([
            ['name' => 'rar_suggestion_de_v2'],
            ['name' => 'rar_suggestion_de_v3'],
            ['name' => 'rar_suggestion_dex_v1'],
            ['name' => 'rar_product_de_v3'],
        ]);

        $aliasManager->expects(self::once())->method('deleteAlias')->with('rar_suggestion_de', 3);
        $deleted = [];
        $collectionManager->method('deleteCollection')->willReturnCallback(
            static function (string $name) use (&$deleted): array {
                $deleted[] = $name;

                return [];
            },
        );
        $collectionManager->expects(self::once())->method('createCollection')->with('rar_suggestion_de', self::SCHEMA, 3);

        self::assertTrue($this->sut->ensure(3, 'de'));
        self::assertSame(['rar_suggestion_de_v2', 'rar_suggestion_de_v3'], $deleted);
    }

    public function test_rule_limit_comes_from_the_store_configuration(): void
    {
        $ruleManager = $this->createMock(AnalyticsRuleManager::class);
        $this->setUpFixture(ruleManager: $ruleManager);

        $this->config = $this->createStub(TypeSenseConfigInterface::class);
        $this->config->method('getSuggestionLimit')->willReturn(250);
        $nameResolver = $this->createStub(CollectionNameResolverInterface::class);
        $nameResolver->method('resolve')->willReturnCallback(
            static fn (string $entityType, string $storeCode): string => "rar_{$entityType}_{$storeCode}",
        );
        $this->collectionManager->method('collectionExists')->willReturn(true);
        $this->collectionManager->method('getCollection')->willReturn(self::SCHEMA);
        $sut = new SuggestionCollectionProvisioner(
            $nameResolver,
            $this->collectionManager,
            $this->aliasManager,
            new SuggestionSchemaProvider(),
            $ruleManager,
            $this->config,
            $this->createStub(LoggerInterface::class),
        );

        $ruleManager->expects(self::once())
            ->method('ensure')
            ->with('rar_suggestion_at_popular', self::callback(
                static fn (array $rule): bool => $rule['params']['limit'] === 250,
            ), 5);

        $sut->ensure(5, 'at');
    }
}
