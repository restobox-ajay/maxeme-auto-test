<?php

declare(strict_types=1);

namespace App\Maxeme\Dto;

use App\Maxeme\Validation\TextField;
use App\Maxeme\Validation\TextTier;
use Symfony\Component\Validator\Constraints as Assert;

/** One row of the Tax Rates form (`rates[id][name]`, `rates[id][rate]`): its name and rate in percent. */
final class TaxRateData extends FormData
{
    public const FIELDS = [
        'name' => 'name',
        'rate' => 'rate',
    ];

    #[TextField(TextTier::Name, 'tax name')]
    #[Assert\NotBlank(message: 'Each tax needs a name.')]
    #[Assert\Length(max: 60)]
    // QA #51: a rate typed into the name box ("6") renamed GST on every new quote and invoice.
    #[Assert\Regex('/\p{L}/u', message: 'A tax name needs letters, e.g. GST or PST (the rate goes in the % box).')]
    #[Assert\Regex(FormData::NOT_A_FORMULA, message: FormData::NOT_A_FORMULA_MESSAGE)]
    public ?string $name = null;

    #[Assert\NotBlank(message: 'Enter each tax rate.')]
    #[Assert\Regex('/^\d{1,2}$|^100$/', message: 'A tax rate is a whole percent from 0 to 100.')]
    public ?string $rate = null;

    protected function toEntityValue(string $property, ?string $value): mixed
    {
        return match ($property) {
            'rate' => (int) $value,
            default => (string) $value,
        };
    }
}
