<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Synonym;

/**
 * The live collection of one entity type in one store view.
 */
class SynonymTarget
{
    public function __construct(
        public readonly string $entityType,
        public readonly int $storeId,
        public readonly int $websiteId,
        public readonly string $alias,
    ) {
    }
}
