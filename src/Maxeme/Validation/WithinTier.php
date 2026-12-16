<?php

declare(strict_types=1);

namespace App\Maxeme\Validation;

use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Compound;

/**
 * An optional amount that must be inside an AmountTier's ceiling (either sign):
 * #[WithinTier(AmountTier::LinePrice)]. Blank and non-numeric values are left to the format rule.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::IS_REPEATABLE)]
final class WithinTier extends Compound
{
    public AmountTier $tier;

    #[HasNamedArguments]
    public function __construct(AmountTier $tier, ?array $groups = null, mixed $payload = null)
    {
        $this->tier = $tier;
        parent::__construct([], $groups, $payload);
    }

    protected function getConstraints(array $options): array
    {
        $max = $this->tier->max();

        return [new Assert\Range(min: '-' . $max, max: $max, notInRangeMessage: $this->tier->message(), invalidMessage: $this->tier->message())];
    }
}
