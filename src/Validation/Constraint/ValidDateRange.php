<?php

declare(strict_types=1);

namespace App\Validation\Constraint;

use Symfony\Component\Validator\Constraint;

/**
 * A date or date-time property inside one of App\Validation\DateBounds' ranges: 'tight' for a
 * scheduling field, 'loose' (the default) for any other. Blank is left to NotBlank.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class ValidDateRange extends Constraint
{
    public function __construct(
        public string $range = 'loose',
        public ?string $message = null,
        ?array $groups = null,
        mixed $payload = null,
    ) {
        parent::__construct(null, $groups, $payload);
    }
}
