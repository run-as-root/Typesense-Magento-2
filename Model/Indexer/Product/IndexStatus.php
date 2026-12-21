<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer\Product;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\MessageQueue\DefaultValueProvider;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\MysqlMq\Model\QueueManagement;
use Magento\Store\Api\StoreRepositoryInterface;
use RunAsRoot\TypeSense\Api\CollectionManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Queue\Publisher\ReindexPublisher;
use Typesense\Exceptions\ObjectNotFound;

class IndexStatus implements ArgumentInterface
{
    private const PRODUCT_QUEUES = [
        ReindexPublisher::PRODUCT_FULL_TOPIC,
        ReindexPublisher::PRODUCT_PARTIAL_TOPIC,
        ReindexPublisher::FOLLOW_UP_TOPIC,
    ];

    public function __construct(
        private readonly StoreRepositoryInterface $stores,
        private readonly TypeSenseConfigInterface $config,
        private readonly CollectionNameResolverInterface $names,
        private readonly CollectionManagerInterface $collections,
        private readonly ImportHistory $history,
        private readonly DefaultValueProvider $transport,
        private readonly ResourceConnection $resource,
    ) {
    }

    /** @return array<string, array<string, string>> */
    public function rows(?string $only = null): array
    {
        $rows = [];
        foreach ($this->stores->getList() as $store) {
            $code = $store->getCode();
            $id = (int) $store->getId();
            if (!$id || ($only !== null && $only !== $code)) {
                continue;
            }

            $row = ['store' => $code, 'status' => 'disabled', 'endpoint' => '-', 'alias' => '-', 'target' => '-',
                'documents' => '-', 'import' => '-'];
            if ($store->getIsActive() && $this->config->isEnabled($id)
                && $this->config->isEntityIndexingEnabled('product', $id)
            ) {
                $host = $this->config->getHost($id);
                $row['endpoint'] = preg_match('/^[\w.:\[\]-]+$/D', $host)
                    ? sprintf('%s://%s:%d', $this->config->getProtocol($id), $host, $this->config->getPort($id))
                    : '-';
                $row['alias'] = $this->names->resolve('product', $code, $id);
                try {
                    // Retrieving through the storefront name follows an alias and also works for plain collections.
                    $info = $this->collections->getCollection($row['alias'], $id);
                    $row['target'] = (string) $info['name'];
                    $row['documents'] = (string) $info['num_documents'];
                    $row['import'] = $this->history->lastFull($row['alias'], $row['target']) ?? '-';
                    $row['status'] = 'connected';
                } catch (ObjectNotFound) {
                    $row['status'] = 'missing';
                } catch (\Throwable) {
                    $row['status'] = 'unavailable';
                }
            }
            $rows[$code] = $row;
        }

        return $rows;
    }

    /** Partial messages span store views, so report backlog once for the whole queue. */
    public function queue(): string
    {
        if (!$this->config->isQueueEnabled()) {
            return 'Direct indexing';
        }

        $connection = $this->transport->getConnection();
        if ($connection !== 'db') {
            return 'External broker · check ' . implode(', ', self::PRODUCT_QUEUES);
        }

        try {
            $db = $this->resource->getConnection();
            $select = $db->select()->from(
                ['s' => $this->resource->getTableName('queue_message_status')],
                ['pending' => 'COUNT(*)', 'oldest' => 'MIN(s.updated_at)'],
            )->joinInner(['q' => $this->resource->getTableName('queue')], 's.queue_id = q.id', [])
                ->where('q.name IN (?)', self::PRODUCT_QUEUES)
                ->where('s.status IN (?)', [
                    QueueManagement::MESSAGE_STATUS_NEW,
                    QueueManagement::MESSAGE_STATUS_IN_PROGRESS,
                    QueueManagement::MESSAGE_STATUS_RETRY_REQUIRED,
                ]);
            $stats = $db->fetchRow($select);
            return sprintf('Database queue · %d pending · oldest update (UTC) %s', $stats['pending'], $stats['oldest'] ?? '-');
        } catch (\Throwable) {
            return 'Database queue · backlog unavailable';
        }
    }
}
