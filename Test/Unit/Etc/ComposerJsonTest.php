<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

final class ComposerJsonTest extends TestCase
{
    public function test_requires_catalog_inventory_but_not_msi(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../../../composer.json'), true);

        self::assertArrayHasKey('magento/module-catalog-inventory', $composer['require']);
        // Shops without MSI replace the inventory packages, so requiring one would block the install.
        self::assertSame([], preg_grep('#^magento/module-inventory#', array_keys($composer['require'])));
    }
}
