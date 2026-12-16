<?php

declare(strict_types=1);

namespace App\Maxeme\Dto;

use App\Maxeme\Validation\TextField;
use App\Maxeme\Validation\TextTier;
use Symfony\Component\Validator\Constraints as Assert;

/** The service reminder template form: Name, Subject, Body (HTML with tags). */
final class ServiceReminderTemplateData extends FormData
{
    public const FIELDS = [
        'name' => 'name',
        'subject' => 'subject',
        'body' => 'body',
    ];

    #[TextField(TextTier::Name, 'name')]
    #[Assert\NotBlank(message: 'Name is required.')]
    #[Assert\Length(max: 120)]
    #[Assert\Regex(FormData::NOT_A_FORMULA, message: FormData::NOT_A_FORMULA_MESSAGE)]
    public ?string $name = null;

    // #896: one line: a CR/LF in a subject is a header-injection shape at send time.
    #[TextField(TextTier::Short, 'subject')]
    #[Assert\NotBlank(message: 'Subject is required.')]
    #[Assert\Length(max: 255)]
    public ?string $subject = null;

    #[Assert\NotBlank(message: 'Body is required.')]
    #[Assert\Length(max: 65535)]
    public ?string $body = null;

    protected function toEntityValue(string $property, ?string $value): mixed
    {
        return (string) $value;
    }
}
