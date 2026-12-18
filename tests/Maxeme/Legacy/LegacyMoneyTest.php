<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Legacy;

use App\Maxeme\Legacy\LegacyMoney;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** #632: the legacy import reads blank, "1,250.00" and "$80" prices as amounts; a billed line's blank price is 0.00. */
final class LegacyMoneyTest extends TestCase
{
    /** @return iterable<string, array{mixed, bool, mixed}> */
    public static function amounts(): iterable
    {
        yield 'blank on a billed line' => ['', true, '0.00'];
        yield 'null on a billed line' => [null, true, '0.00'];
        yield 'spaces on a billed line' => ['  ', true, '0.00'];
        yield 'blank on an optional price stays none' => ['', false, null];
        yield 'thousands comma' => ['1,250.00', true, '1250.00'];
        yield 'dollar sign' => ['$80', true, '80'];
        yield 'both' => ['$1,250.00', true, '1250.00'];
        yield 'prepayment' => ['-11607.14', true, '-11607.14'];
        yield 'plain' => ['12.50', false, '12.50'];
        yield 'junk is copied as it was' => ['abc', true, 'abc'];
    }

    #[DataProvider('amounts')]
    public function testAmount(mixed $typed, bool $blankIsZero, mixed $expected): void
    {
        self::assertSame($expected, LegacyMoney::amount($typed, $blankIsZero));
    }

    public function testRowsCleanTheNamedColumnsOnly(): void
    {
        $rows = iterator_to_array(LegacyMoney::rows([['id' => 1, 'name' => '$ x', 'sale_price' => null, 'unit_price' => '$3']], ['sale_price'], ['unit_price']));

        self::assertSame([['id' => 1, 'name' => '$ x', 'sale_price' => '0.00', 'unit_price' => '3']], $rows);
    }
}
