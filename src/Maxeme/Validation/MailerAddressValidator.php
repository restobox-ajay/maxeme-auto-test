<?php

declare(strict_types=1);

namespace App\Maxeme\Validation;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class MailerAddressValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof MailerAddress) {
            throw new UnexpectedTypeException($constraint, MailerAddress::class);
        }
        if ($value === null || $value === '') {
            return;
        }
        if (!is_string($value) || Text::emailProblem($value) !== null) {
            $this->context->buildViolation($constraint->message)->addViolation();
        }
    }
}
