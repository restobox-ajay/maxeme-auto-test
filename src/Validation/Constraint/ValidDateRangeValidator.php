<?php

declare(strict_types=1);

namespace App\Validation\Constraint;

use App\Validation\DateBounds;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/** A date the shape check lets through but the range does not (year 10000, 1999 for a booking). */
final class ValidDateRangeValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidDateRange) {
            throw new UnexpectedTypeException($constraint, ValidDateRange::class);
        }

        // Blank is NotBlank's to report; text that is not a date is the shape constraint's.
        if ($value === null || $value === '' || !is_string($value) || !DateBounds::looksLikeDate($value)) {
            return;
        }

        $bounds = $constraint->range === 'tight' ? DateBounds::tight() : DateBounds::loose();
        if (!$bounds->containsString($value)) {
            $this->context->buildViolation($constraint->message ?? $bounds->message())->addViolation();
        }
    }
}
