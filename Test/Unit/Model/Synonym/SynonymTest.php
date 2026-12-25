<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Synonym;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RunAsRoot\TypeSense\Model\Synonym\Synonym;

final class SynonymTest extends TestCase
{
    private Synonym $sut;

    protected function setUp(): void
    {
        $this->sut = (new ReflectionClass(Synonym::class))->newInstanceWithoutConstructor();
    }

    public function test_the_default_scope_replaces_all_others(): void
    {
        $this->sut->setScopes(['stores' => [3], 'default' => [0], 'websites' => [1]]);

        self::assertSame(['default' => [0]], $this->sut->getScopes());
    }

    public function test_scopes_are_unique_sorted_and_without_empty_ones(): void
    {
        $this->sut->setScopes(['stores' => [5, '3', 5], 'websites' => []]);

        self::assertSame(['stores' => [3, 5]], $this->sut->getScopes());
    }

    public function test_entity_types_survive_storage(): void
    {
        self::assertSame([], $this->sut->getEntityTypes());

        $this->sut->setEntityTypes(['product', 'category', 'product']);

        self::assertSame('product,category', $this->sut->getData('entity_types'));
        self::assertSame(['product', 'category'], $this->sut->getEntityTypes());
    }
}
