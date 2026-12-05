<?php

declare(strict_types=1);

namespace App\Maxeme\Validation;

/**
 * QA #33: amounts typed the way people write them, "1,250.00", "$80", "$ 1,250", are read as the
 * plain number the money rule expects (1250.00, 80). Only the dollar sign, spaces and thousands
 * commas go; anything else is left for the rule to refuse. maxeme.js does the same in the browser
 * (data-input-rule), so the field's pattern accepts it there too.
 */
final class FormattedInput
{
    /** One typed amount, cleaned; anything that is not an amount comes back as it was. */
    public static function money(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (preg_match('/^\s*(-?)\s*\$?\s*(-?)\s*(\d{1,3}(?:,\d{3})+|\d+)(\.\d+)?\s*$/', $value, $match) !== 1 || ($match[1] !== '' && $match[2] !== '')) {
            return $value;
        }

        return $match[1] . $match[2] . str_replace(',', '', $match[3]) . ($match[4] ?? '');
    }

    /** Cleans every #[Formatted(InputRule::Money|SignedMoney)] property of $data in place. */
    public static function normalize(object $data): void
    {
        foreach ((new \ReflectionObject($data))->getProperties() as $property) {
            foreach ($property->getAttributes(Formatted::class) as $attribute) {
                $rule = $attribute->newInstance()->rule;
                if (($rule === InputRule::Money || $rule === InputRule::SignedMoney) && $property->isPublic() && is_string($value = $property->getValue($data))) {
                    $property->setValue($data, self::money($value));
                }
            }
        }
    }
}
