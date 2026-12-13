<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Search;

use Magento\Store\Model\StoreManagerInterface;
use RunAsRoot\TypeSense\Api\CollectionNameResolverInterface;
use RunAsRoot\TypeSense\Model\Boost\BoostSortBuilder;
use RunAsRoot\TypeSense\Model\Config\TypeSenseConfigInterface;
use RunAsRoot\TypeSense\Model\Listing\CollectionFieldProvider;

class SearchRequestParamsBuilder
{
    public const string CONTEXT_SEARCH = 'search';
    public const string CONTEXT_AUTOCOMPLETE = 'autocomplete';
    public const string CONTEXT_CATEGORY = 'category';

    private const string RECOMMENDED_SORT = 'recommended_score:desc';
    private const string EMBEDDING_FIELD = 'embedding';
    private const array HYBRID_CONTEXTS = [self::CONTEXT_SEARCH, self::CONTEXT_AUTOCOMPLETE];

    public function __construct(
        private readonly SearchParametersProvider $searchParametersProvider,
        private readonly SearchableAttributesProvider $searchableAttributesProvider,
        private readonly TypeSenseConfigInterface $config,
        private readonly BoostSortBuilder $boostSortBuilder,
        private readonly StoreManagerInterface $storeManager,
        private readonly CollectionNameResolverInterface $collectionNameResolver,
        private readonly CollectionFieldProvider $fieldProvider,
    ) {
    }

    /**
     * Typesense parameters for a product search in the given context; templates merge their
     * per-request q/page/filter_by/facet_by on top of this.
     *
     * @return array<string, mixed>
     */
    public function build(string $context, ?int $storeId = null): array
    {
        $fields = $this->searchableAttributesProvider->getWeightedFields($storeId);

        $params = array_merge(
            $this->searchParametersProvider->getParameters($storeId),
            [
                'query_by' => implode(',', array_keys($fields)),
                'query_by_weights' => implode(',', $fields),
                'infix' => $this->buildInfix(array_keys($fields), $storeId),
            ],
        );

        if (!$this->collectionHasEmbedding($storeId)) {
            return $params;
        }

        $params = $this->withoutEmbeddingInHits($params);

        return $this->usesHybridSearch($context, $storeId) ? $this->withHybridSearch($params, $storeId) : $params;
    }

    /**
     * sort_by for "relevance" ordering; null lets Typesense use its default text-match sort.
     * Text match is bucketed so boosting rules reorder products of similar relevance without
     * lifting a weak match above a strong one. With the recommended tie-break enabled and the
     * score indexed, products of equal relevance are ordered by their recommended score last.
     */
    public function getRelevanceSortBy(string $context, ?int $storeId = null): ?string
    {
        $storeId ??= (int) $this->storeManager->getStore()->getId();
        $evalClause = $this->boostSortBuilder->buildEvalClause($context, $storeId);

        $tiebreakClauses = [];
        if ($evalClause !== null) {
            $tiebreakClauses[] = $evalClause . ':desc';
        }
        if ($this->hasRecommendedTiebreak($storeId)) {
            $tiebreakClauses[] = self::RECOMMENDED_SORT;
        }

        if ($tiebreakClauses === []) {
            return null;
        }

        return sprintf(
            '_text_match(buckets: %d):desc,%s',
            $this->config->getBoostTextMatchBuckets($storeId),
            implode(',', $tiebreakClauses),
        );
    }

    // A collection built before the score existed rejects sorting by it, which fails every search.
    private function hasRecommendedTiebreak(int $storeId): bool
    {
        return $this->config->isRecommendedTiebreakEnabled($storeId)
            && $this->fieldProvider->hasField($this->resolveProductCollection($storeId), 'recommended_score', $storeId);
    }

    // A collection built before hybrid search was enabled has no embedding field, and Typesense rejects the request.
    private function collectionHasEmbedding(?int $storeId): bool
    {
        return $this->fieldProvider->hasField($this->resolveProductCollection($storeId), self::EMBEDDING_FIELD, $storeId);
    }

    private function usesHybridSearch(string $context, ?int $storeId): bool
    {
        return in_array($context, self::HYBRID_CONTEXTS, true) && $this->config->isHybridSearchEnabled($storeId);
    }

    private function resolveProductCollection(?int $storeId): string
    {
        $storeId ??= (int) $this->storeManager->getStore()->getId();
        $store = $this->storeManager->getStore($storeId);

        return $this->collectionNameResolver->resolve('product', $store->getCode(), $storeId);
    }

    /**
     * The vectors are large and never displayed, so no context returns them, whether or not hybrid search is on.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function withoutEmbeddingInHits(array $params): array
    {
        $excludedFields = (string) ($params['exclude_fields'] ?? '');
        $params['exclude_fields'] = $excludedFields === ''
            ? self::EMBEDDING_FIELD
            : $excludedFields . ',' . self::EMBEDDING_FIELD;

        return $params;
    }

    /**
     * The embedding field joins query_by with weight 0 (the vector match is weighted by alpha instead); every
     * per-field list gets its entry too, or Typesense rejects the request.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function withHybridSearch(array $params, ?int $storeId): array
    {
        $params['query_by'] .= ',' . self::EMBEDDING_FIELD;
        $params['query_by_weights'] .= ',0';
        if ($params['infix'] !== 'off') {
            $params['infix'] .= ',off';
        }

        $vectorOptions = 'alpha: ' . $this->formatNumber($this->config->getHybridAlpha($storeId));
        $distanceThreshold = $this->config->getHybridDistanceThreshold($storeId);
        if ($distanceThreshold !== null) {
            $vectorOptions .= ', distance_threshold: ' . $this->formatNumber($distanceThreshold);
        }
        $params['vector_query'] = sprintf('%s:([], %s)', self::EMBEDDING_FIELD, $vectorOptions);

        return $params;
    }

    // Plain decimals without exponent or trailing zeros: 0.3, 0.25, 1.
    private function formatNumber(float $number): string
    {
        return rtrim(rtrim(sprintf('%.6F', $number), '0'), '.');
    }

    /** @param string[] $queryBy */
    private function buildInfix(array $queryBy, ?int $storeId): string
    {
        if (!$this->config->isInfixEnabled($storeId)) {
            return 'off';
        }

        $infixFields = $this->config->getInfixFields($storeId);
        $mode = $this->config->getInfixMode($storeId);

        // One entry per query_by field, in order, or Typesense rejects the request.
        $perField = array_map(
            static fn(string $field): string => in_array($field, $infixFields, true) ? $mode : 'off',
            $queryBy,
        );

        return implode(',', $perField);
    }
}
