<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Legacy;

use App\Maxeme\Legacy\LegacyClientFields;
use App\Maxeme\Legacy\LegacyVehicleFields;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #607, owner decision: old data is imported EXACTLY as the shop typed it. The importer never
 * corrects, blanks, splits or moves a value: no VIN letter swaps, no "N/A" → blank, no phone notes
 * split off, no mileage text parsed, no year pivoted, no "SOLD" stripped. The one exception is email
 * (strict: the app sends to it): an invalid address leaves the email field, kept verbatim in a note.
 */
final class LegacyFieldCleaningTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function vehicleText(): iterable
    {
        yield 'plate N/A' => ['license_plate', 'N/A'];
        yield 'plate with odd characters' => ['license_plate', 'ABC*123 (old)'];
        yield 'VIN N/A' => ['vin', 'N/A'];
        yield 'VIN IMPORT' => ['vin', 'IMPORT'];
        yield 'VIN with O instead of 0' => ['vin', '1HGCM82633AOO4352'];
        yield 'VIN 20 chars' => ['vin', '1HGCM82633A004352XYZ'];
        yield 'VIN with country suffix' => ['vin', 'JHMCM56557C404453 - JAPAN'];
        yield 'mileage with MILE' => ['mileage', '84436 MILE'];
        yield 'mileage N/A' => ['mileage', 'N/A'];
        yield 'make with SOLD' => ['manufacturer', 'ACURA (SOLD)'];
        yield 'model with SOLD' => ['model', 'CR-V - SOLD'];
    }

    #[DataProvider('vehicleText')]
    public function testVehicleTextIsImportedAsTyped(string $field, string $typed): void
    {
        [$row, $notes] = LegacyVehicleFields::clean([$field => $typed, 'active' => 1]);

        self::assertSame($typed, $row[$field]);
        self::assertSame(1, $row['active'], 'nothing is marked inactive because of what was typed');
        self::assertSame([], $notes);
    }

    /** @return iterable<string, array{mixed, int}> */
    public static function years(): iterable
    {
        foreach ([0, 20, 98, 216, 1664, 2019] as $year) {
            yield "int $year" => [$year, $year];
            yield "text $year" => [(string) $year, $year];
        }
    }

    #[DataProvider('years')]
    public function testYearIsKeptAsTyped(mixed $typed, int $stored): void
    {
        [$row, $notes] = LegacyVehicleFields::clean(['year' => $typed]);

        self::assertSame($stored, $row['year']);
        self::assertSame([], $notes);
    }

    public function testTextInTheIntegerYearColumnIsKeptVerbatimInANote(): void
    {
        [$row, $notes] = LegacyVehicleFields::clean(['year' => '2015 approx']);

        self::assertNull($row['year']);
        self::assertSame(['Year as typed in the old app: 2015 approx'], $notes);
    }

    /** @return iterable<string, array{string, string}> */
    public static function clientText(): iterable
    {
        yield 'phone with a note' => ['phone_1', '6046188961(太太)'];
        yield 'phone with a name' => ['phone_2', '604-618-8961 (FRANK) 客人朋友'];
        yield 'phone N/A' => ['phone_3', 'N/A'];
    }

    #[DataProvider('clientText')]
    public function testClientTextIsImportedAsTyped(string $field, string $typed): void
    {
        [$row, $notes] = LegacyClientFields::clean([$field => $typed]);

        self::assertSame($typed, $row[$field]);
        self::assertSame([], $notes);
    }

    /** @return iterable<string, array{string}> */
    public static function badEmails(): iterable
    {
        yield 'no dot' => ['name@hotmailcom'];
        yield 'a phone number' => ['7788810569'];
        yield 'two addresses' => ['a@x.com b@y.com'];
    }

    #[DataProvider('badEmails')]
    public function testAnInvalidEmailLeavesTheFieldAndIsKeptVerbatimInANote(string $typed): void
    {
        [$row, $notes] = LegacyClientFields::clean(['email' => $typed]);

        self::assertNull($row['email']);
        self::assertSame(['Email as typed in the old app (not a valid address): ' . $typed], $notes);
    }

    public function testAValidEmailIsKept(): void
    {
        [$row, $notes] = LegacyClientFields::clean(['email' => 'chloe@example.test']);

        self::assertSame('chloe@example.test', $row['email']);
        self::assertSame([], $notes);
    }
}
