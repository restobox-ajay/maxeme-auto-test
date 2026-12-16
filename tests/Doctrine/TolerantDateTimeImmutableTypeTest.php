<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Doctrine\Type\TolerantDateTimeImmutableType;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\DateTimeImmutableType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TolerantDateTimeImmutableTypeTest extends TestCase
{
    private function tolerant(): TolerantDateTimeImmutableType
    {
        return new TolerantDateTimeImmutableType();
    }

    /** @return iterable<string, array{string}> */
    public static function normal(): iterable
    {
        yield 'plain' => ['2024-03-05 08:09:10'];
        yield 'epoch-ish' => ['1970-01-01 00:00:00'];
        yield 'last valid second' => ['9999-12-31 23:59:59'];
        yield 'with microseconds' => ['2024-03-05 08:09:10.123456'];
    }

    #[DataProvider('normal')]
    public function testNormalValuesConvertExactlyAsTheBuiltInTypeDoes(string $value): void
    {
        $platform = new SQLitePlatform();
        $builtIn = (new \ReflectionClass(DateTimeImmutableType::class))->newInstanceWithoutConstructor();

        $expected = $builtIn->convertToPHPValue($value, $platform);
        $actual = $this->tolerant()->convertToPHPValue($value, $platform);

        self::assertEquals($expected, $actual);
        self::assertSame($expected->format('Y-m-d H:i:s.u'), $actual->format('Y-m-d H:i:s.u'));
    }

    public function testNullAndDateTimePassThrough(): void
    {
        $platform = new SQLitePlatform();
        $now = new \DateTimeImmutable();
        self::assertNull($this->tolerant()->convertToPHPValue(null, $platform));
        self::assertSame($now, $this->tolerant()->convertToPHPValue($now, $platform));
    }

    /** @return iterable<string, array{string, string}> */
    public static function poisoned(): iterable
    {
        yield 'year 10000' => ['10000-01-01 05:00:00', '9999-12-31 23:59:59'];
        yield 'year 100000' => ['100000-01-01 00:00:00', '9999-12-31 23:59:59'];
        yield 'garbage' => ['not a date', '9999-12-31 23:59:59'];
    }

    #[DataProvider('poisoned')]
    public function testAnUnreadableValueIsClampedNeverNullAndNeverThrown(string $value, string $expected): void
    {
        $logged = null;
        TolerantDateTimeImmutableType::onClamp(static function (string $v) use (&$logged): void {
            $logged = $v;
        });

        $result = $this->tolerant()->convertToPHPValue($value, new SQLitePlatform());
        TolerantDateTimeImmutableType::onClamp(null);

        self::assertInstanceOf(\DateTimeImmutable::class, $result);
        self::assertSame($expected, $result->format('Y-m-d H:i:s'));
        self::assertSame($value, $logged, 'the bad value is reported, not swallowed');
    }

    public function testTheBuiltInTypeStillThrowsSoTheTestsAboveAreNotVacuous(): void
    {
        $builtIn = (new \ReflectionClass(DateTimeImmutableType::class))->newInstanceWithoutConstructor();

        $this->expectException(\Doctrine\DBAL\Types\Exception\InvalidFormat::class);
        $builtIn->convertToPHPValue('10000-01-01 05:00:00', new SQLitePlatform());
    }
}
