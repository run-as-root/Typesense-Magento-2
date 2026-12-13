<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Console\Command;

use Magento\Framework\Console\Cli;
use Magento\Store\Api\StoreRepositoryInterface;
use RunAsRoot\TypeSense\Model\Indexer\Product\DocumentAudit;
use RunAsRoot\TypeSense\Model\Indexer\Product\IndexStatus;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ProductCheckCommand extends Command
{
    public function __construct(
        private readonly IndexStatus $status,
        private readonly DocumentAudit $audit,
        private readonly StoreRepositoryInterface $stores,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $many = InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY;
        $this->setName('typesense:product:check')
            ->setDescription('Inspect product indexes and compare selected products with their live documents')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code')
            ->addOption('sku', null, $many, 'Product SKU, repeatable')
            ->addOption('id', null, $many, 'Product ID, including deleted products, repeatable')
            ->addOption('repair', null, InputOption::VALUE_NONE, 'Update differing IDs and parents in one store');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = $input->getOption('store');
        $repair = $input->getOption('repair');
        try {
            $ids = $this->audit->resolve($input->getOption('sku'), $input->getOption('id'));
            if ($repair && (!$ids || !$store)) {
                throw new \InvalidArgumentException('Repair requires one --store and at least one --sku or --id.');
            }
            $rows = $this->status->rows($store);
            if (!$rows) {
                throw new \InvalidArgumentException('No matching store view.');
            }
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Cli::RETURN_FAILURE;
        }

        $output->writeln($this->status->queue());
        (new Table($output))->setHeaders(['Store', 'Status', 'Endpoint', 'Alias', 'Live', 'Docs', 'Full import (UTC)'])
            ->setRows(array_map('array_values', array_values($rows)))->render();
        $ok = true;
        foreach ($rows as $code => $row) {
            if ($row['status'] !== 'connected') {
                if ($row['status'] !== 'disabled' || $store !== null) {
                    $ok = false;
                }
                continue;
            }
            if (!$ids) {
                continue;
            }

            try {
                $storeId = (int) $this->stores->get((string) $code)->getId();
                $changes = $this->audit->compare($storeId, $row['alias'], $ids);
                foreach ($changes as $id => $change) {
                    $output->writeln(sprintf('%s product %d · %s', $code, $id, $change));
                }
                if ($repair && $changes) {
                    $this->audit->repair($storeId, array_keys($changes));
                    $changes = $this->audit->compare($storeId, $row['alias'], $ids);
                }
                $output->writeln(sprintf('%s · %d checked, %d differences remaining', $code, count($ids), count($changes)));
                $ok = $ok && !$changes;
            } catch (\Throwable) {
                $output->writeln(sprintf('<error>Check failed for %s. Verify the store connection and import logs.</error>', $code));
                $ok = false;
            }
        }
        return $ok ? Cli::RETURN_SUCCESS : Cli::RETURN_FAILURE;
    }
}
