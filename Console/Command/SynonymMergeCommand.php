<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Console\Command;

use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;
use RunAsRoot\TypeSense\Api\Data\SynonymInterface;
use RunAsRoot\TypeSense\Model\Synonym\CollectionSynonymMerger;
use RunAsRoot\TypeSense\Model\Synonym\ScopeLabels;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SynonymMergeCommand extends Command
{
    private const OPTION_DRY_RUN = 'dry-run';

    public function __construct(
        private readonly CollectionSynonymMerger $merger,
        private readonly ScopeLabels $scopeLabels,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('typesense:synonyms:merge')
            ->setDescription(
                'Merge equal synonyms of single collections into shared synonyms that cover the same collections',
            )
            ->addOption(self::OPTION_DRY_RUN, null, InputOption::VALUE_NONE, 'Report what would change, save nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption(self::OPTION_DRY_RUN);

        try {
            $result = $this->merger->merge($dryRun);
        } catch (\Throwable $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }

        $total = 0;
        $exitCode = Command::SUCCESS;
        foreach ($result['merged'] as $merged) {
            $total += $merged['count'];
            $output->writeln(sprintf(
                '%s: %d merged (%s; %s)',
                $this->describe($merged['synonym']),
                $merged['count'],
                implode(', ', $this->scopeLabels->getLabels($merged['synonym'])),
                implode(', ', $merged['synonym']->getEntityTypes()),
            ));
            foreach ($merged['failures'] as $alias => $message) {
                $exitCode = Command::FAILURE;
                $output->writeln(sprintf(
                    '<comment>  %s not updated (%s); save the shared synonym in the Admin to try again</comment>',
                    $alias,
                    $message,
                ));
            }
        }
        foreach ($result['skipped'] as $typesenseId) {
            $output->writeln(sprintf(
                '<comment>%s skipped: a shared synonym with this ID has other words or another scope</comment>',
                $typesenseId,
            ));
        }
        if ($result['covered'] > 0) {
            $output->writeln(sprintf(
                '%d merged into existing shared synonyms with the same ID and words',
                $result['covered'],
            ));
        }

        $output->writeln(sprintf(
            '<info>%d collection synonyms merged, %d shared synonyms created%s</info>',
            $total + $result['covered'],
            count($result['merged']),
            $dryRun ? ' (dry run)' : '',
        ));

        return $exitCode;
    }

    private function describe(SharedSynonymInterface $synonym): string
    {
        $words = implode(', ', $synonym->getSynonyms());

        return $synonym->getType() === SynonymInterface::TYPE_ONE_WAY
            ? sprintf('%s → %s', $synonym->getRoot(), $words)
            : $words;
    }
}
