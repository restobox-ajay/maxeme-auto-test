<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Validation;

use App\Maxeme\Validation\RowLimits;
use PHPUnit\Framework\TestCase;

/** #808: too many rows or fields fail loudly instead of half saving. */
final class RowLimitsTest extends TestCase
{
    public function testFieldCountCountsNestedLeavesLikeMaxInputVars(): void
    {
        self::assertSame(4, RowLimits::fieldCount(['a' => '1', 'jobs' => [['n' => 'x', 'lines' => [['q' => '1'], ['q' => '2']]]]]));
    }

    public function testAFormAtTheServersFieldLimitCountsAsTruncated(): void
    {
        $posted = array_fill(0, 1000, 'x');
        self::assertTrue(RowLimits::truncated($posted, 1000), 'exactly the limit: PHP stopped reading here');
        self::assertFalse(RowLimits::truncated(array_fill(0, 999, 'x'), 1000));
        self::assertNotNull(RowLimits::truncationMessage($posted, 1000));
        self::assertNull(RowLimits::truncationMessage(['a' => '1'], 1000));
    }

    public function testOverflowMessageOnlyWhenOverTheCap(): void
    {
        self::assertNull(RowLimits::overflowMessage('services', RowLimits::SERVICES, RowLimits::SERVICES));
        self::assertStringContainsString('at most 60 services (61 were sent)', (string) RowLimits::overflowMessage('services', 61, RowLimits::SERVICES));
    }
}
