<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Search;

use InvalidArgumentException;

/** Bounded, merchant-authored smoke tests. Every query must return at least one product. */
class RankingChecks
{
    /** @return list<array{query: string, top: int, include: list<string>, exclude: list<string>}> */
    public function parse(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }

        $checks = json_decode($json);
        if (!is_array($checks) || count($checks) > 25) {
            throw new InvalidArgumentException('Use a JSON list of up to 25 search checks.');
        }

        $rules = [];
        foreach ($checks as $i => $check) {
            $query = $check->query ?? '';
            $top = $check->top ?? 5;
            if (!is_object($check)
                || in_array(null, get_object_vars($check), true)
                || array_diff(array_keys(get_object_vars($check)), ['query', 'top', 'include', 'exclude'])
                || !is_string($query) || trim($query) === '' || mb_strlen($query) > 200
                || !is_int($top) || $top < 1 || $top > 50
            ) {
                throw new InvalidArgumentException(sprintf('Check %d needs a query and a top limit from 1 to 50.', $i + 1));
            }
            $include = $this->skus($check->include ?? []);
            $exclude = $this->skus($check->exclude ?? []);
            if (count($include) > $top || array_intersect($include, $exclude)) {
                throw new InvalidArgumentException(sprintf('Check %d has conflicting SKU expectations.', $i + 1));
            }
            $rules[] = ['query' => trim($query), 'top' => $top, 'include' => $include, 'exclude' => $exclude];
        }
        return $rules;
    }

    /** @return list<string> */
    private function skus(mixed $values): array
    {
        if (!is_array($values) || count($values) > 50) {
            throw new InvalidArgumentException('Use up to 50 SKU strings per list.');
        }
        foreach ($values as $sku) {
            if (!is_string($sku) || trim($sku) === '') {
                throw new InvalidArgumentException('Every SKU must be a non-empty string.');
            }
        }
        return array_values(array_unique(array_map('trim', $values)));
    }

    /**
     * @param array{include: list<string>, exclude: list<string>} $check
     * @param list<string> $ranked
     * @return list<string>
     */
    public function failures(array $check, array $ranked): array
    {
        $failures = $ranked === [] ? ['zero results'] : [];
        foreach (array_diff($check['include'], $ranked) as $sku) {
            $failures[] = 'missing ' . $sku;
        }
        foreach (array_intersect($check['exclude'], $ranked) as $sku) {
            $failures[] = 'unexpected ' . $sku;
        }
        return $failures;
    }
}
