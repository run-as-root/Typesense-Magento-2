<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;
use RunAsRoot\TypeSense\Model\Search\RankingChecks as Rules;

class RankingChecks extends Value
{
    public function beforeSave()
    {
        try {
            (new Rules())->parse((string) $this->getValue());
        } catch (\InvalidArgumentException $e) {
            throw new LocalizedException(__('Invalid search checks. %1', $e->getMessage()));
        }
        return parent::beforeSave();
    }
}
