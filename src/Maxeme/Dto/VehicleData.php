<?php

declare(strict_types=1);

namespace App\Maxeme\Dto;

use App\Maxeme\Enum\MileageUnit;
use App\Maxeme\Validation\ContactFormat;
use App\Maxeme\Validation\Formatted;
use App\Maxeme\Validation\InputRule;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** The vehicle form (legacy cns_vehicle_info_form). Every field is optional, as in the legacy app. */
final class VehicleData extends FormData
{
    public const FIELDS = [
        'manufacturer' => 'manufacturer',
        'model' => 'model',
        'year' => 'year',
        'vin' => 'vin',
        'license_plate' => 'licensePlate',
        'mileage' => 'mileage',
        'mileage_unit' => 'mileageUnit',
        'color' => 'color',
        'note' => 'note',
    ];

    #[Assert\Length(max: 255)]
    public ?string $manufacturer = null;

    #[Assert\Length(max: 255)]
    public ?string $model = null;

    /** Typed as text, stored as a number (the legacy column is an integer). */
    #[Assert\Regex(pattern: '/^\d{4}$/', message: 'Year must be four digits, e.g. 2016.')]
    #[Assert\Callback([self::class, 'validateYear'])]
    public ?string $year = null;

    /**
     * Owner decision (#607): VIN and licence plate are free text, like phones. The app does not judge
     * what a VIN is: pre-1981 cars and imports registered in Canada carry chassis numbers that are not
     * 17-character VINs. Only the column length is enforced.
     */
    #[Assert\Length(max: 255)]
    public ?string $vin = null;

    #[Assert\Length(max: 255)]
    public ?string $licensePlate = null;

    /** Kilometres or miles as a whole number ("150000" or "150,000"); legacy rows also hold "84436 MILES". */
    #[Formatted(InputRule::Mileage)]
    public ?string $mileage = null;

    #[Assert\Choice(choices: ['km', 'miles'], message: 'Choose KM or miles.')]
    public ?string $mileageUnit = null;

    #[Assert\Length(max: 255)]
    public ?string $color = null;

    #[Assert\Length(max: 255)]
    public ?string $note = null;

    protected function toEntityValue(string $property, ?string $value): mixed
    {
        return match (true) {
            $property === 'year' && $value !== null => (int) $value,
            $property === 'mileageUnit' => MileageUnit::fromValue($value),
            // "88,000" is stored as 88000; a VIN and a plate in capitals (audit fix 34181b0).
            $property === 'mileage' => ContactFormat::normalizeMileage($value),
            $property === 'vin', $property === 'licensePlate' => $value !== null ? strtoupper(trim($value)) : null,
            default => $value,
        };
    }

    /** The first cars to the year after this one (next year's models are on sale now). */
    public static function maxYear(): int
    {
        return (int) date('Y') + 1;
    }

    public static function validateYear(?string $year, ExecutionContextInterface $context): void
    {
        if ($year !== null && ctype_digit($year) && ((int) $year < 1900 || (int) $year > self::maxYear())) {
            $context->buildViolation(sprintf('Year must be between 1900 and %d.', self::maxYear()))->addViolation();
        }
    }
}
