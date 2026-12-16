<?php

declare(strict_types=1);

namespace App\Maxeme\Dto;

use App\Maxeme\Validation\AmountTier;
use App\Maxeme\Validation\Formatted;
use App\Maxeme\Validation\InputRule;
use App\Maxeme\Validation\WithinTier;
use Symfony\Component\Validator\Constraints as Assert;

/** The service form (legacy cns_services_info_form). */
final class ServiceItemData extends FormData
{
    public const FIELDS = [
        'name' => 'name',
        'preferred_name' => 'preferredName',
        'price' => 'price',
        'category_id' => 'categoryId',
        'tax_class_id' => 'taxClassId',
    ];

    /** The legacy column is NOT NULL, and a blank name was a 500 error there. */
    #[Assert\NotBlank(message: 'Name is required.')]
    #[Assert\Length(max: 255)]
    #[Assert\Regex(FormData::NOT_A_FORMULA, message: FormData::NOT_A_FORMULA_MESSAGE)]
    public ?string $name = null;

    #[Assert\Length(max: 255)]
    public ?string $preferredName = null;

    #[Formatted(InputRule::Money)]
    #[WithinTier(AmountTier::LinePrice)]
    public ?string $price = null;

    /** A ServiceCategory id; the controller turns it into the category. */
    #[Assert\Regex('/^\d+$/', message: 'Choose a category from the list.')]
    public ?string $categoryId = null;

    /** A Config › Settings › Tax Classes id, or blank for none; the controller looks it up. */
    #[Assert\Regex('/^\d+$/', message: 'Choose a tax class from the list.')]
    public ?string $taxClassId = null;


    protected function managedElsewhere(): array
    {
        return ['categoryId', 'taxClassId'];
    }

    protected function toEntityValue(string $property, ?string $value): mixed
    {
        return match ($property) {
            'name' => (string) $value,
            // Stored as dollars and cents (QA #33: typed "1,250.00" arrives as 1250.00).
            'price' => \App\Maxeme\Accounting\Money::rounded($value),
            default => $value,
        };
    }
}
