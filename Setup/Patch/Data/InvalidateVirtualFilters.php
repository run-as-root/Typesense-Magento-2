<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/** Recompile persisted filters on first read using the corrected group and option semantics. */
class InvalidateVirtualFilters implements DataPatchInterface
{
    public function __construct(private readonly ModuleDataSetupInterface $setup)
    {
    }

    public function apply(): self
    {
        $this->setup->getConnection()->update(
            $this->setup->getTable('run_as_root_typesense_category_virtual_rule'),
            ['compiled_filter_cache' => null],
            'compiled_filter_cache IS NOT NULL',
        );
        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
