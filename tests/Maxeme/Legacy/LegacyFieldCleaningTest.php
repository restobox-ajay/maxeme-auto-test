<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Legacy;

use App\Maxeme\Legacy\LegacyClientFields;
use App\Maxeme\Legacy\LegacyVehicleFields;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** #607: the real bad values from the old app, each made valid on import without losing anything. */
final class LegacyFieldCleaningTest extends TestCase
{
    /** @return iterable<string, array{string, mixed, mixed, ?string}> field, input, kept value, text the notes must contain */
    public static function vehicleCases(): iterable
    {
        foreach (['N/A', 'n/a', ' NA ', 'none', '-', 'Unknown', 'IMPORT'] as $placeholder) {
            yield "plate placeholder $placeholder" => ['license_plate', $placeholder, null, null];
            yield "vin placeholder $placeholder" => ['vin', $placeholder, null, null];
        }
        yield 'plate kept' => ['license_plate', 'ABC 123-X', 'ABC 123-X', null];
        yield 'vin lower case and spaces' => ['vin', ' 1hgcm82633a 004352 ', '1HGCM82633A004352', null];
        yield 'vin letter O for 0' => ['vin', '1HGCM82633AO04352', '1HGCM82633A004352', 'Old VIN as typed: 1HGCM82633AO04352'];
        yield 'vin I and Q' => ['vin', '1HGCM82633AI0435Q', '1HGCM82633A104350', 'Old VIN as typed: 1HGCM82633AI0435Q'];
        yield 'vin 18 chars' => ['vin', '1HGCM82633A0043521', null, '1HGCM82633A0043521'];
        yield 'vin 23 chars' => ['vin', '1HGCM82633A00435212345EE', null, '1HGCM82633A00435212345EE'];
        yield 'vin junk' => ['vin', 'SEE REGISTRATION!', null, 'SEE REGISTRATION!'];
        yield 'mileage MILE' => ['mileage', '84436 MILE', '84436', null];
        yield 'mileage MILES' => ['mileage', '219823 MILES', '219823', null];
        yield 'mileage MI' => ['mileage', '103379 mi', '103379', null];
        yield 'mileage KM' => ['mileage', '120000 KM', '120000', null];
        yield 'mileage N/A' => ['mileage', 'N/A', null, null];
        yield 'mileage number alone' => ['mileage', '150000', '150000', null];
        yield 'mileage no number' => ['mileage', 'LOW', null, 'LOW'];
        yield 'year 0' => ['year', 0, null, 'Old year: 0'];
        yield 'year 20' => ['year', 20, 2020, null];
        yield 'year 27 (pivot)' => ['year', 27, 2027, null];
        yield 'year 28' => ['year', 28, 1928, null];
        yield 'year 98' => ['year', 98, 1998, null];
        yield 'year 216' => ['year', 216, null, 'Old year: 216'];
        yield 'year 1664' => ['year', 1664, null, 'Old year: 1664'];
        yield 'year 2016' => ['year', 2016, 2016, null];
        yield 'year this year + 2' => ['year', (int) date('Y') + 2, (int) date('Y') + 2, null];
        yield 'year this year + 3' => ['year', (int) date('Y') + 3, null, 'Old year'];
    }

    #[DataProvider('vehicleCases')]
    public function testVehicleField(string $field, mixed $input, mixed $expected, ?string $noteText): void
    {
        [$row, $notes] = LegacyVehicleFields::clean([$field => $input, 'mileage_unit' => 'km']);

        self::assertSame($expected, $row[$field] ?? null);
        if ($noteText === null) {
            self::assertSame([], $notes);
        } else {
            self::assertStringContainsString($noteText, implode(' ', $notes));
        }
    }

    public function testMileageUnit(): void
    {
        foreach (['84436 MILE' => 'miles', '103379 MI' => 'miles', '120000 KM' => 'km', '150000' => 'km'] as $text => $unit) {
            self::assertSame($unit, LegacyVehicleFields::clean(['mileage' => $text, 'mileage_unit' => 'km'])[0]['mileage_unit'], (string) $text);
        }
    }

    /** @return iterable<string, array{string, ?string, ?string}> */
    public static function phoneCases(): iterable
    {
        yield 'note in brackets' => ['6046188961(太太)', '6046188961', '(太太)'];
        yield 'note after space' => ['604-618-8961 (FRANK) 客人朋友', '6046188961', '(FRANK) 客人朋友'];
        yield 'plus kept' => ['+1 604 618 8961', '+16046188961', null];
        yield 'plain' => ['604-285-8200', '6042858200', null];
        yield 'N/A' => ['N/A', null, null];
    }

    #[DataProvider('phoneCases')]
    public function testPhone(string $input, ?string $phone, ?string $note): void
    {
        [$row, $notes] = LegacyClientFields::clean(['phone_1' => $input, 'email' => null]);

        self::assertSame($phone, $row['phone_1']);
        self::assertSame($note === null ? [] : ['Phone 1 note: ' . $note], $notes);
    }

    public function testBadEmailsGoToTheNote(): void
    {
        foreach (['7788810569', 'name@hotmailcom'] as $bad) {
            [$row, $notes] = LegacyClientFields::clean(['email' => $bad]);
            self::assertNull($row['email']);
            self::assertStringContainsString($bad, implode(' ', $notes));
        }
        self::assertSame('a@b.ca', LegacyClientFields::clean(['email' => ' a@b.ca '])[0]['email']);
    }
}
