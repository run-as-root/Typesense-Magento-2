<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Console\Command;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Synonym\CollectionSynonymImporter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Typesense\Exceptions\ObjectNotFound;

class SynonymImportCommand extends Command
{
    private const OPTION_SOURCE = 'source';
    private const OPTION_ENTITY = 'entity';
    private const OPTION_STORE = 'store';
    private const OPTION_DRY_RUN = 'dry-run';
    private const ENTITIES = ['product', 'category'];
    private const STORE_PLACEHOLDER = '{store}';

    public function __construct(
        private readonly StoreRepositoryInterface $storeRepository,
        private readonly TypeSenseConfigInterface $config,
        private readonly CollectionNameResolverInterface $nameResolver,
        private readonly CollectionSynonymImporter $importer,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('typesense:synonyms:import')
            ->setDescription(
                'Import the synonyms of an existing Typesense collection into the module\'s synonym store and '
                . 'push them to the store view\'s collection. Safe to run again.',
            )
            ->addOption(
                self::OPTION_SOURCE,
                null,
                InputOption::VALUE_REQUIRED,
                'Source collection name pattern; {store} is replaced by the store code, e.g. shop_{store}-products',
            )
            ->addOption(
                self::OPTION_ENTITY,
                null,
                InputOption::VALUE_REQUIRED,
                'Entity type whose collection receives the synonyms',
                'product',
            )
            ->addOption(self::OPTION_STORE, null, InputOption::VALUE_REQUIRED, 'Store code (default: all stores)')
            ->addOption(self::OPTION_DRY_RUN, null, InputOption::VALUE_NONE, 'Report what would change, save nothing');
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

        $entity = (string) $input->getOption(self::OPTION_ENTITY);
        if (!in_array($entity, self::ENTITIES, true)) {
            $output->writeln(sprintf('<error>--entity must be one of: %s.</error>', implode(', ', self::ENTITIES)));

            return Command::FAILURE;
        }

        $storeCode = $input->getOption(self::OPTION_STORE);
        try {
            $stores = $storeCode === null ? $this->storeRepository->getList() : [$this->storeRepository->get($storeCode)];
        } catch (NoSuchEntityException) {
            $output->writeln(sprintf('<error>Unknown store "%s".</error>', $storeCode));

            return Command::FAILURE;
        }

        $dryRun = (bool) $input->getOption(self::OPTION_DRY_RUN);
        $result = Command::SUCCESS;
        foreach ($stores as $store) {
            if (!$this->importStore($store, $sourcePattern, $entity, $dryRun, $output)) {
                $result = Command::FAILURE;
            }
        }

        return $result;
    }

    private function importStore(
        StoreInterface $store,
        string $sourcePattern,
        string $entity,
        bool $dryRun,
        OutputInterface $output,
    ): bool {
        $storeId = (int) $store->getId();
        $code = (string) $store->getCode();
        if ($code === 'admin' || !$store->getIsActive() || !$this->config->isEnabled($storeId)) {
            return true;
        }

        $source = str_replace(self::STORE_PLACEHOLDER, $code, $sourcePattern);
        try {
            $alias = $this->nameResolver->resolve($entity, $code, $storeId);
            $stats = $this->importer->import($source, $alias, $dryRun);
        } catch (ObjectNotFound) {
            $output->writeln(sprintf('<comment>%s: source collection %s not found, skipped</comment>', $code, $source));

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Synonym import failed for store', ['store' => $code, 'error' => $e->getMessage()]);
            $output->writeln(sprintf('<error>%s: %s</error>', $code, $e->getMessage()));

            return false;
        }

        $output->writeln(sprintf(
            '%s: %d created, %d updated, %d unchanged, %d failed%s',
            $code,
            $stats['created'],
            $stats['updated'],
            $stats['unchanged'],
            $stats['failed'],
            $dryRun ? ' (dry run)' : '',
        ));

        return $stats['failed'] === 0;
    }
}
