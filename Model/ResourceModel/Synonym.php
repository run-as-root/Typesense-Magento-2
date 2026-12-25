<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\ResourceModel;

use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use RunAsRoot\TypeSense\Api\Data\SharedSynonymInterface;

class Synonym extends AbstractDb
{
    public const SCOPE_TABLE = 'run_as_root_typesense_synonym_scope';

    protected function _construct(): void
    {
        $this->_init('run_as_root_typesense_synonym', 'synonym_id');
    }

    protected function _afterSave(AbstractModel $object)
    {
        if ($object->hasData('scopes')) {
            $this->saveScopes((int) $object->getId(), (array) $object->getData('scopes'));
        }

        return parent::_afterSave($object);
    }

    /**
     * @param int[] $synonymIds
     * @return array<int, array<string, int[]>> scopes by synonym ID
     */
    public function getScopes(array $synonymIds): array
    {
        if ($synonymIds === []) {
            return [];
        }

        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getTable(self::SCOPE_TABLE), ['synonym_id', 'scope', 'scope_id'])
            ->where('synonym_id IN (?)', $synonymIds, \Zend_Db::INT_TYPE)
            ->order(['synonym_id', 'scope', 'scope_id']);

        $scopes = [];
        $rows = $connection->fetchAll($select);
        foreach ($rows as $row) {
            $scopes[(int) $row['synonym_id']][(string) $row['scope']][] = (int) $row['scope_id'];
        }

        return $scopes;
    }

    /**
     * @return int[]
     */
    public function getIdsByStore(int $storeId, int $websiteId): array
    {
        $connection = $this->getConnection();
        $scopeIds = [
            SharedSynonymInterface::SCOPE_DEFAULT => 0,
            SharedSynonymInterface::SCOPE_WEBSITES => $websiteId,
            SharedSynonymInterface::SCOPE_STORES => $storeId,
        ];
        $select = $connection->select()->distinct()->from($this->getTable(self::SCOPE_TABLE), ['synonym_id']);
        foreach ($scopeIds as $scope => $scopeId) {
            $select->orWhere(
                $connection->quoteInto('scope = ?', $scope) . $connection->quoteInto(' AND scope_id = ?', $scopeId),
            );
        }

        return array_map('intval', $connection->fetchCol($select));
    }

    /**
     * @return array<string, int> number of synonyms by collection alias, shared ones left out
     */
    public function getCountsByCollection(): array
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable(), ['collection', 'synonym_count' => new \Zend_Db_Expr('COUNT(*)')])
            ->where('collection <> ?', '')
            ->group('collection')
            ->order('collection');

        return array_map('intval', $connection->fetchPairs($select));
    }

    /**
     * @param array<string, int[]> $scopes
     */
    private function saveScopes(int $synonymId, array $scopes): void
    {
        $connection = $this->getConnection();
        $table = $this->getTable(self::SCOPE_TABLE);
        $connection->delete($table, ['synonym_id = ?' => $synonymId]);

        $rows = [];
        foreach ($scopes as $scope => $scopeIds) {
            foreach ($scopeIds as $scopeId) {
                $rows[] = ['synonym_id' => $synonymId, 'scope' => $scope, 'scope_id' => $scopeId];
            }
        }
        if ($rows !== []) {
            $connection->insertMultiple($table, $rows);
        }
    }
}
