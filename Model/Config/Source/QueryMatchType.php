<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

class QueryMatchType implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'exact', 'label' => __('Exact')],
            ['value' => 'contains', 'label' => __('Contains')],
        ];
    }
}
