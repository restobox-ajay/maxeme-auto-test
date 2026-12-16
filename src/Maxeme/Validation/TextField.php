<?php

declare(strict_types=1);

namespace App\Maxeme\Validation;

/**
 * Puts a FormData string property on a TextTier: #[TextField(TextTier::Name)]. FormData::fromArray()
 * then runs the posted value through Text::clean() (invisible / control characters removed, one line
 * kept to one line, cap enforced), and RecordWriter::validate() reports what Text refused.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class TextField
{
    public function __construct(
        public readonly TextTier $tier,
        /** What the message calls the field; defaults to the form field's name. */
        public readonly ?string $label = null,
    ) {
    }
}
