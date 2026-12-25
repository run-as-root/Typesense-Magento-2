<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Console\Command;

use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Console\Command\SynonymMergeCommand;
use RunAsRoot\TypeSense\Model\Synonym\CollectionSynonymMerger;
use RunAsRoot\TypeSense\Model\Synonym\ScopeLabels;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SynonymMergeCommandTest extends TestCase
{
    public function test_reports_what_was_merged_skipped_and_not_updated(): void
    {
        $synonym = $this->createStub(SharedSynonymInterface::class);
        $synonym->method('getType')->willReturn('one-way');
        $synonym->method('getRoot')->willReturn('strudel');
        $synonym->method('getSynonyms')->willReturn(['apfelstrudel']);
        $synonym->method('getEntityTypes')->willReturn(['product', 'category']);
        $merger = $this->createMock(CollectionSynonymMerger::class);
        $merger->expects(self::once())->method('merge')->with(false)->willReturn([
            'merged' => [['synonym' => $synonym, 'count' => 20, 'failures' => ['product_de' => 'Not Found']]],
            'covered' => 2,
            'skipped' => ['syn_9'],
        ]);
        $tester = $this->tester($merger);

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString(
            'strudel → apfelstrudel: 20 merged (All Store Views; product, category)',
            $tester->getDisplay(),
        );
        self::assertStringContainsString('product_de not updated (Not Found)', $tester->getDisplay());
        self::assertStringContainsString('syn_9 skipped', $tester->getDisplay());
        self::assertStringContainsString('2 merged into existing shared synonyms', $tester->getDisplay());
        self::assertStringContainsString(
            '22 collection synonyms merged, 1 shared synonyms created',
            $tester->getDisplay(),
        );
    }

    public function test_nothing_to_merge_is_a_success(): void
    {
        $merger = $this->createStub(CollectionSynonymMerger::class);
        $merger->method('merge')->willReturn(['merged' => [], 'covered' => 0, 'skipped' => []]);

        self::assertSame(Command::SUCCESS, $this->tester($merger)->execute([]));
    }

    public function test_an_error_fails_the_command(): void
    {
        $merger = $this->createStub(CollectionSynonymMerger::class);
        $merger->method('merge')->willThrowException(new \RuntimeException('db down'));
        $tester = $this->tester($merger);

        self::assertSame(Command::FAILURE, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('db down', $tester->getDisplay());
    }

    private function tester(CollectionSynonymMerger $merger): CommandTester
    {
        $labels = $this->createStub(ScopeLabels::class);
        $labels->method('getLabels')->willReturn(['All Store Views']);

        return new CommandTester(new SynonymMergeCommand($merger, $labels));
    }
}
