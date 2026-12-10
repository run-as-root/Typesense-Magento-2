<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Listing;

/**
 * The fixed sort options plus those other modules add through di.xml. An extra option cannot replace a fixed one.
 */
class SortOptionPool
{
    /**
     * @param array<string, array{label: string, value: string, code: string}> $extraOptions option key => option
     */
    public function __construct(
        private readonly array $extraOptions = [],
    ) {
    }

    /**
     * @return array<string, array{label: string, value: string, code: string}>
     */
    public function getOptions(): array
    {
        return SortOptionProvider::STATIC_OPTIONS + $this->extraOptions;
    }
}
