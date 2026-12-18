<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Console\Command;

use Magento\Framework\App\State;
use Magento\Framework\Console\Cli;
use RunAsRoot\TypeSense\Api\IndexerOrchestratorInterface;
use RunAsRoot\TypeSense\Model\Indexer\EntityIndexerPool;
use RunAsRoot\TypeSense\Model\Indexer\IndexableStoreResolver;
use RunAsRoot\TypeSense\Model\Indexer\Product\StockIndexerModeCheck;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ReindexCommand extends Command
{
    private const OPTION_ENTITY = 'entity';

    public function __construct(
        private readonly IndexerOrchestratorInterface $orchestrator,
        private readonly EntityIndexerPool $indexerPool,
        private readonly State $appState,
        private readonly IndexableStoreResolver $storeResolver,
        private readonly StockIndexerModeCheck $stockIndexerModeCheck,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('typesense:reindex')
            ->setDescription('Reindex entities into Typesense')
            ->addOption(
                self::OPTION_ENTITY,
                null,
                InputOption::VALUE_OPTIONAL,
                'Entity type to reindex (product, category, cms_page, suggestion, customer, order, store, system_config).'
                . ' If omitted, reindexes all enabled ones.',
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $entityType = $input->getOption(self::OPTION_ENTITY);

        if ($entityType !== null && !$this->indexerPool->hasIndexer($entityType)) {
            $output->writeln(sprintf(
                '<error>Unknown entity type "%s". Valid types: %s</error>',
                $entityType,
                implode(', ', array_keys($this->indexerPool->getAll())),
            ));

            return Cli::RETURN_FAILURE;
        }

        try {
            $this->appState->setAreaCode(\Magento\Framework\App\Area::AREA_FRONTEND);
        } catch (\Magento\Framework\Exception\LocalizedException) {
            // Area code already set
        }

        if ($entityType !== null && !$this->isIndexedAnywhere($entityType)) {
            $this->writeSkipped($output, $entityType);

            return Cli::RETURN_SUCCESS;
        }

        $this->warnAboutStockIndexerMode($output, $entityType);

        try {
            if ($entityType === null) {
                $output->writeln('<info>Reindexing all entity types...</info>');
                $this->reportDisabledEntityTypes($output);
                $this->orchestrator->reindexAll();
                $output->writeln('<info>Reindex complete.</info>');
            } else {
                $output->writeln(sprintf('<info>Reindexing entity type: %s</info>', $entityType));
                $this->orchestrator->reindex($entityType);
                $output->writeln(sprintf('<info>Reindex complete for: %s</info>', $entityType));
            }
        } catch (\Throwable $e) {
            $output->writeln(sprintf('<error>Reindex failed: %s</error>', $e->getMessage()));

            return Cli::RETURN_FAILURE;
        }

        return Cli::RETURN_SUCCESS;
    }

    private function reportDisabledEntityTypes(OutputInterface $output): void
    {
        $entityTypes = array_keys($this->indexerPool->getAll());
        foreach ($entityTypes as $entityType) {
            if (!$this->isIndexedAnywhere($entityType)) {
                $this->writeSkipped($output, $entityType);
            }
        }
    }

    private function warnAboutStockIndexerMode(OutputInterface $output, ?string $entityType): void
    {
        if ($entityType !== null && $entityType !== 'product') {
            return;
        }

        if (!$this->isIndexedAnywhere('product') || !$this->stockIndexerModeCheck->hasDifferentModes()) {
            return;
        }

        $output->writeln(
            '<comment>typesense_product and cataloginventory_stock run in different indexer modes.'
            . ' Without MSI, stock changes can then stay stale in Typesense. Run both in the same mode.</comment>',
        );
    }

    private function isIndexedAnywhere(string $entityType): bool
    {
        return $this->storeResolver->getStores($entityType) !== [];
    }

    private function writeSkipped(OutputInterface $output, string $entityType): void
    {
        $output->writeln(sprintf(
            '<comment>Skipping %1$s: indexing is disabled in every active store with TypeSense enabled'
            . ' (run_as_root_typesense/indexing/%1$s_enabled).</comment>',
            $entityType,
        ));
    }
}
