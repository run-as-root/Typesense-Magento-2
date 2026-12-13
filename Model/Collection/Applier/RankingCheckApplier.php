<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Collection\Applier;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Api\PostSwapApplierInterface;
use RunAsRoot\TypeSense\Api\TypeSenseClientFactoryInterface;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Search\RankingChecks;
use RunAsRoot\TypeSense\Model\Search\SearchRequestParamsBuilder;

class RankingCheckApplier implements PostSwapApplierInterface
{
    private const PREFIX = 'run_as_root_typesense/search/';

    public function __construct(
        private readonly ScopeConfigInterface $scope,
        private readonly RankingChecks $checks,
        private readonly TypeSenseClientFactoryInterface $clients,
        private readonly CollectionNameResolverInterface $names,
        private readonly SearchRequestParamsBuilder $params,
        private readonly TypeSenseConfigInterface $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function apply(string $entityType, int $storeId, string $storeCode, string $collectionName): void
    {
        if ($entityType !== 'product') {
            return;
        }

        $json = (string) $this->scope->getValue(self::PREFIX . 'ranking_checks', ScopeInterface::SCOPE_STORE, $storeId);
        try {
            $rules = $this->checks->parse($json);
            if (!$rules) {
                return;
            }
            $live = $this->names->resolve('product', $storeCode, $storeId);
            $params = $this->searchParams($storeId);
            $searches = [];
            foreach ($rules as $check) {
                foreach ([$live, $collectionName] as $collection) {
                    $searches[] = [
                        'collection' => $collection,
                        'q' => $check['query'],
                        'per_page' => $check['top'],
                    ] + $params;
                }
            }

            $client = $this->clients->create($storeId);
            $response = $client->multiSearch->perform(['searches' => $searches]);
            $results = $response['results'] ?? [];
            $failed = 0;
            foreach ($rules as $i => $check) {
                $before = $results[2 * $i] ?? [];
                $after = $results[2 * $i + 1] ?? [];
                if (!isset($after['hits'])) {
                    throw new \RuntimeException('Candidate query failed for check ' . ($i + 1));
                }
                $ranked = $this->skus($after);
                $errors = $this->checks->failures($check, $ranked);
                $failed += (int) ($errors !== []);
                $this->logger->log($errors ? 'warning' : 'info', 'Typesense ranking comparison', [
                    'store' => $storeCode,
                    'query' => $check['query'],
                    'live' => isset($before['hits']) ? $this->skus($before) : null,
                    'candidate' => $ranked,
                    'failures' => $errors,
                ]);
            }
            if ($failed) {
                throw new \RuntimeException(sprintf('%d search ranking checks failed for %s.', $failed, $storeCode));
            }
        } catch (\Throwable $e) {
            $this->logger->error('Typesense ranking checks failed for ' . $storeCode, ['exception' => $e]);
            if ($this->scope->isSetFlag(self::PREFIX . 'block_on_ranking_failure', ScopeInterface::SCOPE_STORE, $storeId)) {
                throw new \RuntimeException('Search ranking validation failed for ' . $storeCode, 0, $e);
            }
        }
    }

    /** @return array<string, mixed> */
    private function searchParams(int $storeId): array
    {
        $context = SearchRequestParamsBuilder::CONTEXT_SEARCH;
        $params = $this->params->build($context, $storeId);
        $sort = $this->params->getRelevanceSortBy($context, $storeId);
        if ($this->config->isInStockFirst($storeId)) {
            // Match the listing's three-sort-field cap without splitting commas inside _eval expressions.
            if ($sort !== null && str_contains($sort, '_eval(')) {
                $sort = preg_replace('/,recommended_score:desc$/', '', $sort);
            }
            $sort = 'in_stock:desc,' . ($sort ?: '_text_match:desc');
        }
        if ($sort) {
            $params['sort_by'] = $sort;
        }

        return [
            'filter_by' => 'visibility:[3,4]',
            'enable_analytics' => false,
            'include_fields' => 'sku',
        ] + $params;
    }

    /** @return list<string> */
    private function skus(array $result): array
    {
        return array_column(array_column($result['hits'], 'document'), 'sku');
    }
}
