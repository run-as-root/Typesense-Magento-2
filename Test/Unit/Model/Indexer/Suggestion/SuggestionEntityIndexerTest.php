<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Indexer\Suggestion;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\SelfMaintainedEntityInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Indexer\Suggestion\SuggestionEntityIndexer;
use RunAsRoot\TypeSense\Model\Indexer\Suggestion\SuggestionSchemaProvider;
use RunAsRoot\TypeSense\Model\Suggestion\SuggestionCollectionProvisioner;
use RunAsRoot\TypeSense\Model\Suggestion\SuggestionPruner;
use RunAsRoot\TypeSense\Model\Suggestion\SuggestionSeeder;

final class SuggestionEntityIndexerTest extends TestCase
{
    private function createSubject(
        ?SuggestionCollectionProvisioner $provisioner = null,
        ?SuggestionSeeder $seeder = null,
        ?SuggestionPruner $pruner = null,
        ?TypeSenseConfigInterface $config = null,
    ): SuggestionEntityIndexer {
        return new SuggestionEntityIndexer(
            new SuggestionSchemaProvider(),
            $provisioner ?? $this->createStub(SuggestionCollectionProvisioner::class),
            $seeder ?? $this->createStub(SuggestionSeeder::class),
            $pruner ?? $this->createStub(SuggestionPruner::class),
            $config ?? $this->createStub(TypeSenseConfigInterface::class),
            $this->createStub(LoggerInterface::class),
        );
    }

    public function test_is_a_self_maintained_entity_with_the_analytics_schema(): void
    {
        $sut = $this->createSubject();
        self::assertInstanceOf(SelfMaintainedEntityInterface::class, $sut);
        self::assertSame('suggestion', $sut->getEntityType());
        self::assertSame('typesense_suggestion', $sut->getIndexerCode());
        self::assertSame(
            [
                ['name' => 'q', 'type' => 'string'],
                ['name' => 'count', 'type' => 'int32'],
                ['name' => 'is_valid', 'type' => 'bool', 'optional' => true],
            ],
            $sut->getSchemaFields(),
        );
        self::assertSame([], iterator_to_array($sut->buildDocuments([], 3)));
    }

    public function test_a_newly_created_collection_is_seeded_from_the_magento_search_terms(): void
    {
        $config = $this->createMock(TypeSenseConfigInterface::class);
        $config->method('isSuggestionIndexingEnabled')->with(3)->willReturn(true);
        $provisioner = $this->createMock(SuggestionCollectionProvisioner::class);
        $provisioner->expects(self::once())->method('ensure')->with(3, 'de')->willReturn(true);

        $seeder = $this->createMock(SuggestionSeeder::class);
        $seeder->expects(self::once())
            ->method('seed')
            ->with(3, 'de')
            ->willReturn(['total' => 2, 'imported' => 2, 'existing' => 0, 'failed' => 0]);
        $pruner = $this->createMock(SuggestionPruner::class);
        $pruner->expects(self::once())->method('prune')->with(3, 'de');

        $sut = $this->createSubject($provisioner, $seeder, $pruner, $config);
        $sut->provision(3, 'de');
    }

    public function test_an_existing_collection_is_not_seeded_again_but_pruned(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('isSuggestionIndexingEnabled')->willReturn(true);
        $provisioner = $this->createStub(SuggestionCollectionProvisioner::class);
        $provisioner->method('ensure')->willReturn(false);

        $seeder = $this->createMock(SuggestionSeeder::class);
        $seeder->expects(self::never())->method('seed');
        $pruner = $this->createMock(SuggestionPruner::class);
        $pruner->expects(self::once())->method('prune')->with(3, 'de');

        $sut = $this->createSubject($provisioner, $seeder, $pruner, $config);
        $sut->provision(3, 'de');
    }

    public function test_stores_with_suggestions_disabled_are_skipped(): void
    {
        $config = $this->createStub(TypeSenseConfigInterface::class);
        $config->method('isSuggestionIndexingEnabled')->willReturn(false);

        $provisioner = $this->createMock(SuggestionCollectionProvisioner::class);
        $provisioner->expects(self::never())->method('ensure');
        $seeder = $this->createMock(SuggestionSeeder::class);
        $seeder->expects(self::never())->method('seed');
        $pruner = $this->createMock(SuggestionPruner::class);
        $pruner->expects(self::never())->method('prune');

        $sut = $this->createSubject($provisioner, $seeder, $pruner, $config);
        $sut->provision(3, 'de');
    }
}
