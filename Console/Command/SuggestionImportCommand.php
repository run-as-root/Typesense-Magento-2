<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Console\Command;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Suggestion\AnalyticsQueryKey;
use RunAsRoot\TypeSense\Model\Suggestion\SuggestionCollectionProvisioner;
use RunAsRoot\TypeSense\Model\Suggestion\SuggestionPruner;
use RunAsRoot\TypeSense\Model\Suggestion\SuggestionSeeder;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Typesense\Exceptions\ObjectNotFound;

class SuggestionImportCommand extends Command
{
    private const OPTION_SOURCE = 'source';
    private const OPTION_STORE = 'store';
    private const STORE_PLACEHOLDER = '{store}';
    private const OUTCOME_SKIPPED = 'skipped';
    private const OUTCOME_SOURCE_MISSING = 'source_missing';
    private const OUTCOME_IMPORTED = 'imported';
    private const OUTCOME_FAILED = 'failed';

    public function __construct(
        private readonly StoreRepositoryInterface $storeRepository,
        private readonly TypeSenseConfigInterface $config,
        private readonly TypeSenseClientFactoryInterface $clientFactory,
        private readonly AnalyticsQueryKey $queryKey,
        private readonly SuggestionCollectionProvisioner $provisioner,
        private readonly SuggestionSeeder $seeder,
        private readonly SuggestionPruner $pruner,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('typesense:suggestions:import')
            ->setDescription(
                'Import the search suggestions of an existing Typesense collection into the suggestion '
                . 'collections, then prune them. Terms already present keep their count, so it is safe to run again.',
            )
            ->addOption(
                self::OPTION_SOURCE,
                null,
                InputOption::VALUE_REQUIRED,
                'Source collection name pattern; {store} is replaced by the store code, e.g. shop_{store}-suggestions',
            )
            ->addOption(self::OPTION_STORE, null, InputOption::VALUE_REQUIRED, 'Store code (default: all stores)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $sourcePattern = (string) $input->getOption(self::OPTION_SOURCE);
        if (!str_contains($sourcePattern, self::STORE_PLACEHOLDER)) {
            $output->writeln(sprintf(
                '<error>--source must contain %s, which is replaced by each store code.</error>',
                self::STORE_PLACEHOLDER,
            ));

            return Command::FAILURE;
        }

        $storeCode = $input->getOption(self::OPTION_STORE);
        try {
            $stores = $storeCode === null
                ? $this->storeRepository->getList()
                : [$this->storeRepository->get($storeCode)];
        } catch (NoSuchEntityException) {
            $output->writeln(sprintf('<error>Unknown store "%s".</error>', $storeCode));

            return Command::FAILURE;
        }

        $outcomes = [];
        foreach ($stores as $store) {
            $outcomes[] = $this->importStore($store, $sourcePattern, $output);
        }

        return $this->exitCode($outcomes, $output);
    }

    /**
     * Any failed store fails the command. So does a run in which every store that looked for its source collection
     * missed it, which is most likely a mistyped --source pattern.
     *
     * @param list<string> $outcomes
     */
    private function exitCode(array $outcomes, OutputInterface $output): int
    {
        if (in_array(self::OUTCOME_FAILED, $outcomes, true)) {
            return Command::FAILURE;
        }
        if (in_array(self::OUTCOME_SOURCE_MISSING, $outcomes, true)
            && !in_array(self::OUTCOME_IMPORTED, $outcomes, true)
        ) {
            $output->writeln('<error>No store found its source collection; check the --source pattern.</error>');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function importStore(StoreInterface $store, string $sourcePattern, OutputInterface $output): string
    {
        $storeId = (int) $store->getId();
        $code = (string) $store->getCode();
        if ($code === 'admin' || !$store->getIsActive() || !$this->config->isEnabled($storeId)) {
            return self::OUTCOME_SKIPPED;
        }
        if (!$this->config->isSuggestionIndexingEnabled($storeId)) {
            $output->writeln(sprintf('%s: suggestions disabled, skipped', $code));

            return self::OUTCOME_SKIPPED;
        }

        $source = str_replace(self::STORE_PLACEHOLDER, $code, $sourcePattern);
        try {
            $rows = $this->readSourceRows($source, $storeId);
        } catch (ObjectNotFound) {
            $output->writeln(
                sprintf('<comment>%s: source collection %s not found, skipped</comment>', $code, $source),
            );

            return self::OUTCOME_SOURCE_MISSING;
        } catch (\Throwable $e) {
            $output->writeln(sprintf('<error>%s: %s</error>', $code, $e->getMessage()));

            return self::OUTCOME_FAILED;
        }

        try {
            $this->provisioner->ensure($storeId, $code);
            $stats = $this->seeder->seedRows($storeId, $code, $rows);
            $pruned = $this->pruner->prune($storeId, $code);
        } catch (\Throwable $e) {
            $output->writeln(sprintf('<error>%s: %s</error>', $code, $e->getMessage()));

            return self::OUTCOME_FAILED;
        }

        $output->writeln(sprintf(
            '%s: %d imported, %d already present, %d failed; pruned: %d shown, %d without results, %d deleted',
            $code,
            $stats['imported'],
            $stats['existing'],
            $stats['failed'],
            $pruned['valid'],
            $pruned['invalid'],
            $pruned['deleted'],
        ));

        return $stats['failed'] === 0 ? self::OUTCOME_IMPORTED : self::OUTCOME_FAILED;
    }

    /**
     * Documents whose query normalizes to the same term are merged. Only the most popular terms are kept: more than
     * the suggestion limit would be trimmed by Typesense anyway.
     *
     * @return list<array{query: string, popularity: int}>
     * @throws ObjectNotFound
     */
    private function readSourceRows(string $source, int $storeId): array
    {
        $client = $this->clientFactory->create($storeId);
        $export = $client->collections[$source]->documents->export(['include_fields' => 'q,count']);

        $counts = [];
        foreach (explode("\n", $export) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $document = json_decode($line, true);
            if (!is_array($document) || !is_string($document['q'] ?? null)) {
                continue;
            }
            $count = $document['count'] ?? null;
            $query = $this->queryKey->normalize($document['q']);
            $counts[$query] = ($counts[$query] ?? 0) + (is_numeric($count) ? (int) $count : 0);
        }

        $rows = [];
        foreach ($counts as $query => $popularity) {
            $rows[] = ['query' => (string) $query, 'popularity' => $popularity];
        }

        usort($rows, static fn (array $a, array $b): int => $b['popularity'] <=> $a['popularity']);

        return array_slice($rows, 0, $this->config->getSuggestionLimit($storeId));
    }
}
