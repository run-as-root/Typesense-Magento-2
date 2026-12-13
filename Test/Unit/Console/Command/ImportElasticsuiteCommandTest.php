<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Console\Command;

use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Console\Command\ImportElasticsuiteCommand;
use RunAsRoot\TypeSense\Model\ElasticSuite\BoostRuleImporter;
use RunAsRoot\TypeSense\Model\ElasticSuite\CategoryFilterImporter;
use RunAsRoot\TypeSense\Model\ElasticSuite\CategoryPositionImporter;
use RunAsRoot\TypeSense\Model\ElasticSuite\ImportReport;
use RunAsRoot\TypeSense\Model\ElasticSuite\StoreScope;
use RunAsRoot\TypeSense\Model\ElasticSuite\SynonymImporter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class ImportElasticsuiteCommandTest extends TestCase
{
    private function createTester(
        ?SynonymImporter $synonymImporter = null,
        ?BoostRuleImporter $boostRuleImporter = null,
        ?CategoryPositionImporter $positionImporter = null,
        ?StoreScope $storeScope = null,
        ?CategoryFilterImporter $filterImporter = null,
    ): CommandTester {
        return new CommandTester(new ImportElasticsuiteCommand(
            $synonymImporter ?? $this->createStub(SynonymImporter::class),
            $boostRuleImporter ?? $this->createStub(BoostRuleImporter::class),
            $positionImporter ?? $this->createStub(CategoryPositionImporter::class),
            $storeScope ?? $this->createStub(StoreScope::class),
            $filterImporter ?? $this->createStub(CategoryFilterImporter::class),
        ));
    }

    public function test_without_section_options_every_section_is_imported(): void
    {
        $synonymImporter = $this->createMock(SynonymImporter::class);
        $synonymImporter->expects(self::once())->method('import')
            ->with(self::isInstanceOf(ImportReport::class), false, null);
        $boostRuleImporter = $this->createMock(BoostRuleImporter::class);
        $boostRuleImporter->expects(self::once())->method('import');
        $positionImporter = $this->createMock(CategoryPositionImporter::class);
        $positionImporter->expects(self::once())->method('import');
        $filterImporter = $this->createMock(CategoryFilterImporter::class);
        $filterImporter->expects(self::once())->method('import');

        $tester = $this->createTester(
            synonymImporter: $synonymImporter,
            boostRuleImporter: $boostRuleImporter,
            positionImporter: $positionImporter,
            filterImporter: $filterImporter,
        );
        self::assertSame(0, $tester->execute([]));
    }

    public function test_section_options_select_what_is_imported_and_options_are_passed_on(): void
    {
        $synonymImporter = $this->createMock(SynonymImporter::class);
        $synonymImporter->expects(self::once())->method('import')
            ->with(self::isInstanceOf(ImportReport::class), true, 'de');
        $boostRuleImporter = $this->createMock(BoostRuleImporter::class);
        $boostRuleImporter->expects(self::never())->method('import');
        $positionImporter = $this->createMock(CategoryPositionImporter::class);
        $positionImporter->expects(self::never())->method('import');
        $filterImporter = $this->createMock(CategoryFilterImporter::class);
        $filterImporter->expects(self::never())->method('import');

        $tester = $this->createTester(
            synonymImporter: $synonymImporter,
            boostRuleImporter: $boostRuleImporter,
            positionImporter: $positionImporter,
            filterImporter: $filterImporter,
        );
        $tester->execute(['--synonyms' => true, '--dry-run' => true, '--store' => 'de']);

        self::assertStringContainsString('Dry run: nothing is written.', $tester->getDisplay());
    }

    public function test_summary_lists_counts_skip_reasons_and_notes(): void
    {
        $synonymImporter = $this->createStub(SynonymImporter::class);
        $synonymImporter->method('import')->willReturnCallback(static function (ImportReport $report): void {
            $report->created(ImportReport::SYNONYMS, 2);
            $report->unchanged(ImportReport::SYNONYMS);
            $report->skipped(ImportReport::SYNONYMS, 'thesaurus #4 group 1', 'a single term');
            $report->skipped(ImportReport::SYNONYMS, 'thesaurus #4 group 2', 'a single term');
            $report->note(ImportReport::SYNONYMS, 'pushed later');
        });

        $tester = $this->createTester($synonymImporter);
        $tester->execute(['--synonyms' => true]);

        $display = $tester->getDisplay();
        self::assertStringContainsString('synonyms: 2 created, 0 updated, 1 unchanged, 2 skipped', $display);
        self::assertStringContainsString(
            'skipped 2x: a single term (thesaurus #4 group 1, thesaurus #4 group 2)',
            $display,
        );
        self::assertStringContainsString('note: pushed later', $display);
    }

    public function test_long_skip_lists_are_shortened_unless_verbose(): void
    {
        $synonymImporter = $this->createStub(SynonymImporter::class);
        $synonymImporter->method('import')->willReturnCallback(static function (ImportReport $report): void {
            $groups = range(1, 7);
            foreach ($groups as $group) {
                $report->skipped(ImportReport::SYNONYMS, 'group ' . $group, 'a single term');
            }
        });

        $tester = $this->createTester($synonymImporter);
        $tester->execute(['--synonyms' => true]);
        self::assertStringContainsString(
            '(group 1, group 2, group 3, group 4, group 5, +2 more)',
            $tester->getDisplay(),
        );

        $tester->execute(['--synonyms' => true], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        self::assertStringContainsString('group 6, group 7)', $tester->getDisplay());
    }

    public function test_position_import_ends_with_the_reindex_hint(): void
    {
        $tester = $this->createTester();
        $tester->execute(['--positions' => true]);

        self::assertStringContainsString('bin/magento typesense:reindex --entity=product', $tester->getDisplay());
    }

    public function test_filter_import_ends_with_the_cache_hint_unless_dry_run(): void
    {
        $filterImporter = $this->createMock(CategoryFilterImporter::class);
        $filterImporter->expects(self::exactly(2))->method('import');

        $tester = $this->createTester(filterImporter: $filterImporter);
        $tester->execute(['--filters' => true]);
        self::assertStringContainsString('Clean the full page cache', $tester->getDisplay());

        $tester->execute(['--filters' => true, '--dry-run' => true]);
        self::assertStringNotContainsString('Clean the full page cache', $tester->getDisplay());
    }

    public function test_unknown_store_view_fails_before_importing(): void
    {
        $storeScope = $this->createMock(StoreScope::class);
        $storeScope->method('getStores')->with('xx')->willThrowException(
            new LocalizedException(__('Store view "xx" is not an active store view with Typesense enabled.')),
        );
        $synonymImporter = $this->createMock(SynonymImporter::class);
        $synonymImporter->expects(self::never())->method('import');

        $tester = $this->createTester(synonymImporter: $synonymImporter, storeScope: $storeScope);
        self::assertSame(1, $tester->execute(['--store' => 'xx']));
        self::assertStringContainsString('Store view "xx" is not an active store view', $tester->getDisplay());
    }

    public function test_a_failing_section_is_reported_and_the_others_still_run(): void
    {
        $synonymImporter = $this->createStub(SynonymImporter::class);
        $synonymImporter->method('import')->willThrowException(new \RuntimeException('Connection refused'));
        $boostRuleImporter = $this->createMock(BoostRuleImporter::class);
        $boostRuleImporter->expects(self::once())->method('import');

        $tester = $this->createTester($synonymImporter, $boostRuleImporter);
        self::assertSame(1, $tester->execute(['--synonyms' => true, '--boosts' => true]));
        self::assertStringContainsString('synonyms failed: Connection refused', $tester->getDisplay());
    }
}
