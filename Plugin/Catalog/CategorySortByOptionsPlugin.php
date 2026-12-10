<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Plugin\Catalog;

use Magento\Catalog\Model\Category\Attribute\Source\Sortby;
use RunAsRoot\TypeSense\Model\Listing\SortOptionPool;

/**
 * Offers the sort codes of the module's sort options in the admin category's "Available Product Listing Sort By"
 * and "Default Product Listing Sort By", so a category can be set to e.g. "recommended".
 */
class CategorySortByOptionsPlugin
{
    public function __construct(
        private readonly SortOptionPool $sortOptionPool,
    ) {
    }

    /**
     * @param array<int, array{label: mixed, value: string}> $result
     * @return array<int, array{label: mixed, value: string}>
     */
    public function afterGetAllOptions(Sortby $subject, array $result): array
    {
        $knownCodes = array_column($result, 'value');
        $knownCodes[] = 'position';

        foreach ($this->sortOptionPool->getOptions() as $option) {
            if (in_array($option['code'], $knownCodes, true)) {
                continue;
            }

            $result[] = ['label' => __($option['label']), 'value' => $option['code']];
            $knownCodes[] = $option['code'];
        }

        return $result;
    }
}
