<?php

declare(strict_types=1);

namespace App\Maxeme\Validation;

use Symfony\Component\Validator\Constraint;

/**
 * The email tier as a constraint: the address must pass the rule the mailer applies when it builds the
 * recipient (Text::emailProblem), so a value accepted here can never be one every send fails on.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::IS_REPEATABLE)]
final class MailerAddress extends Constraint
{
    public function __construct(public string $message = 'Enter a valid email address.', ?array $groups = null, mixed $payload = null)
    {
        parent::__construct(null, $groups, $payload);
    }
}
