<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Synonym;

/**
 * The live collection of one entity type in one store view.
 */
readonly class SynonymTarget
{
    public function __construct(
        public string $entityType,
        public int $storeId,
        public int $websiteId,
        public string $alias,
    ) {
    }
}
