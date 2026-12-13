<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Model\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Search\RankingChecks;

final class RankingChecksTest extends TestCase
{
    public function test_disabled_empty_and_failed_expectations(): void
    {
        $checks = new RankingChecks();
        self::assertSame([], $checks->parse(' '));
        self::assertSame([], $checks->parse('[]'));
        $rule = $checks->parse('[{"query":" bag ","include":["A"],"exclude":["B"]}]')[0];
        self::assertSame('bag', $rule['query']);
        self::assertSame(5, $rule['top']);
        self::assertSame([], $checks->failures($rule, ['C', 'A']));
        self::assertSame(['missing A', 'unexpected B'], $checks->failures($rule, ['B']));
        self::assertSame(['zero results', 'missing A'], $checks->failures($rule, []));
    }

    public static function invalidRules(): iterable
    {
        yield ['{'];
        yield ['{}'];
        yield ['[{}]'];
        yield ['[{"query":"bag","top":null}]'];
        yield ['[{"query":"bag","include":null}]'];
        yield ['[{"query":"bag","top":0}]'];
        yield ['[{"query":"bag","top":51}]'];
        yield ['[{"query":"bag","skus":["A"]}]'];
        yield ['[{"query":"bag","include":[1]}]'];
        yield ['[{"query":"bag","include":["A"],"exclude":["A"]}]'];
        yield [json_encode(array_fill(0, 26, ['query' => 'bag']))];
    }

    /** @dataProvider invalidRules */
    #[DataProvider('invalidRules')]
    public function test_rejects_malformed_or_unbounded_checks(string $input): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new RankingChecks())->parse($input);
    }
}
