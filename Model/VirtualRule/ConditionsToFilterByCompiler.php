<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\VirtualRule;

use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Exception\LocalizedException;

class ConditionsToFilterByCompiler
{
    public const NO_MATCH_FILTER = 'id:=__typesense_virtual_category_no_match__';

    private const CHILDREN_KEY = 'conditions';

    private const OPERATOR_MAP = [
        '==' => ':=',
        '!=' => ':!=',
        '>=' => ':>=',
        '<=' => ':<=',
        '>'  => ':>',
        '<'  => ':<',
    ];

    private const INVERSE = [
        '==' => '!=', '!=' => '==', '>=' => '<', '<=' => '>', '>' => '<=', '<' => '>=',
        '()' => '!()', '!()' => '()',
    ];

    public function __construct(private readonly EavConfig $eavConfig)
    {
    }

    /** @param array<string, mixed> $node Magento's getConditions()->asArray() tree. */
    public function compile(array $node, ?int $storeId = null): string
    {
        return $this->compileNode($node, $storeId, false);
    }

    /** @param array<string, mixed> $node */
    private function compileNode(array $node, ?int $storeId, bool $negated): string
    {
        if (!isset($node[self::CHILDREN_KEY]) && !isset($node['aggregator'])) {
            return $this->compileLeaf($node, $storeId, $negated);
        }

        // Magento omits the conditions key for an empty combine.
        $children = $node[self::CHILDREN_KEY] ?? [];
        if ($children === []) {
            return self::NO_MATCH_FILTER;
        }

        // ALL FALSE means every child must be false. Negating a nested group also reverses its join.
        $any = ($node['aggregator'] ?? 'all') === 'any';
        $join = $any !== $negated ? ' || ' : ' && ';
        $negateChildren = $negated === (bool) ($node['value'] ?? true);
        $parts = array_map(
            fn (array $child): string => '(' . $this->compileNode($child, $storeId, $negateChildren) . ')',
            $children,
        );

        return implode($join, $parts);
    }

    /** @param array<string, mixed> $node */
    private function compileLeaf(array $node, ?int $storeId, bool $negated): string
    {
        $attribute = (string) ($node['attribute'] ?? '');
        $operator = (string) ($node['operator'] ?? '==');
        $value = $node['value'] ?? null;
        if ($attribute === '' || $value === null || $value === '' || $value === []) {
            throw new LocalizedException(__('Virtual category condition is missing an attribute or value.'));
        }
        if (!isset(self::INVERSE[$operator])
            || ($attribute !== 'price' && in_array($operator, ['>', '>=', '<', '<='], true))
        ) {
            throw new LocalizedException(__('Unsupported virtual category operator "%1".', $operator));
        }
        if ($negated) {
            $operator = self::INVERSE[$operator];
        }

        if ($operator === '()' || $operator === '!()') {
            $values = is_array($value) ? $value : explode(',', (string) $value);
            $formatted = [];
            foreach ($values as $item) {
                if (!is_scalar($item) || trim((string) $item) === '') {
                    throw new LocalizedException(__('Invalid value in condition list.'));
                }
                $formatted[] = $this->fieldValue($attribute, trim((string) $item), $storeId);
            }
            $prefix = $operator === '!()' ? ':!=' : ':=';
            return $attribute . $prefix . '[' . implode(',', $formatted) . ']';
        }

        if (!is_scalar($value)) {
            throw new LocalizedException(__('Virtual category condition value must be scalar for operator "%1".', $operator));
        }

        return $attribute . self::OPERATOR_MAP[$operator] . $this->fieldValue($attribute, $value, $storeId);
    }

    private function fieldValue(string $code, mixed $value, ?int $storeId): string
    {
        if (in_array($code, ['price', 'category_ids'], true) && !is_numeric($value)) {
            throw new LocalizedException(__('The value of "%1" must be numeric.', $code));
        }

        if (!in_array($code, Condition\Product::CORE_FILTERABLE_ATTRIBUTES, true)) {
            /** @var \Magento\Eav\Model\Entity\Attribute\AbstractAttribute|null $attribute */
            $attribute = $this->eavConfig->getAttribute(Product::ENTITY, $code);
            if ($attribute && in_array($attribute->getFrontendInput(), ['select', 'multiselect', 'boolean'], true)) {
                // EAV config shares the attribute object across store views in the same process.
                $originalStore = $attribute->getData('store_id');
                try {
                    $attribute->setData('store_id', $storeId);
                    /** @var mixed $label Custom sources may also return arrays or null. */
                    $label = $attribute->getSource()->getOptionText($value);
                } finally {
                    $attribute->setData('store_id', $originalStore);
                }
                if ($label === false || $label === null || is_array($label) || (string) $label === '') {
                    throw new LocalizedException(__('Unknown option for "%1".', $code));
                }
                $value = (string) $label;
            }
        }

        return $this->formatValue($value);
    }

    private function formatValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_numeric($value)) {
            return (string) $value;
        }

        $stringValue = (string) $value;

        if ($stringValue === 'true' || $stringValue === 'false') {
            return $stringValue;
        }

        if (str_contains($stringValue, '`') || str_ends_with($stringValue, '\\')) {
            throw new LocalizedException(
                __('Virtual category condition values may not contain a backtick or end with a backslash.'),
            );
        }

        return '`' . $stringValue . '`';
    }
}
