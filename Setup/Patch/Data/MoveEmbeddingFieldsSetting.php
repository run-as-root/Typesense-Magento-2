<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Moves "Embedding Source Fields" from the Conversational Search group to Semantic & Hybrid Search, in every scope.
 * A value already saved under the new path is overwritten: the setting the admin made before is the one in use.
 */
class MoveEmbeddingFieldsSetting implements DataPatchInterface
{
    private const string OLD_PATH = 'run_as_root_typesense/conversational_search/embedding_fields';
    private const string NEW_PATH = 'run_as_root_typesense/semantic_search/embedding_fields';

    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
    ) {
    }

    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('core_config_data');

        $select = $connection->select()
            ->from($table, ['scope', 'scope_id', 'value'])
            ->where('path = ?', self::OLD_PATH);
        $oldRows = $connection->fetchAll($select);
        if ($oldRows === []) {
            return $this;
        }

        $newRows = [];
        foreach ($oldRows as $row) {
            $newRows[] = [
                'scope' => $row['scope'],
                'scope_id' => $row['scope_id'],
                'path' => self::NEW_PATH,
                'value' => $row['value'],
            ];
        }

        $connection->insertOnDuplicate($table, $newRows, ['value']);
        $connection->delete($table, ['path = ?' => self::OLD_PATH]);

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
