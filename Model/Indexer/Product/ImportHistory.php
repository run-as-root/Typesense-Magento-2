<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

use Magento\Framework\FlagManager;
use Psr\Log\LoggerInterface;

class ImportHistory
{
    public function __construct(
        private readonly FlagManager $flags,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Avoid attributing a newer import to an older target after rollback. */
    public function record(string $alias, string $collection): void
    {
        try {
            $this->flags->saveFlag($this->key($alias), [
                'collection' => $collection,
                'time' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('Could not record the last product import.', ['exception' => $e]);
        }
    }

    public function lastFull(string $alias, string $collection): ?string
    {
        $value = $this->flags->getFlagData($this->key($alias));
        return is_array($value) && ($value['collection'] ?? null) === $collection ? $value['time'] ?? null : null;
    }

    private function key(string $alias): string
    {
        return 'typesense_product_import_' . hash('sha256', $alias);
    }
}
