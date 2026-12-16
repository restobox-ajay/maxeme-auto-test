<?php

declare(strict_types=1);

namespace App\Maxeme\Dto;

use App\Maxeme\Validation\ContactFormat;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The client form (legacy cns_client_info_form): Add New Person, Edit the Client, and the profile's
 * Client Profile tab. Every field is optional, as in the legacy app. Addresses and notes are their
 * own records (ClientAddressData, NoteBook). A client needs a name of some kind; the email and phones
 * must look like one.
 */
final class ClientData extends FormData
{
    public const FIELDS = [
        'first_name' => 'firstName',
        'last_name' => 'lastName',
        'preferred_name' => 'preferredName',
        'email' => 'email',
        'phone_1' => 'phone1',
        'phone_2' => 'phone2',
        'phone_3' => 'phone3',
        'phone_4' => 'phone4',
    ];

    #[Assert\Length(max: 255)]
    public ?string $firstName = null;

    #[Assert\Length(max: 255)]
    public ?string $lastName = null;

    #[Assert\Length(max: 255)]
    public ?string $preferredName = null;

    #[Assert\Length(max: 255)]
    #[Assert\Email(message: 'Enter a valid email address, e.g. name@example.com.')]
    #[\App\Maxeme\Validation\MailerAddress(message: 'Enter a valid email address, e.g. name@example.com.')]
    public ?string $email = null;

    /*
     * Phones take free text like the old system (QA #19, asked for by Ken): "604-618-8961 (太太)",
     * "6043135978 (FRANK) 客人朋友", "607-5088 KW". Digits-only numbers are still stored as digits
     * and shown as 604-285-8200; the digits stay searchable and are what the duplicate check compares.
     */

    #[Assert\Length(max: 40)]
    public ?string $phone1 = null;

    #[Assert\Length(max: 40)]
    public ?string $phone2 = null;

    #[Assert\Length(max: 40)]
    public ?string $phone3 = null;

    #[Assert\Length(max: 40)]
    public ?string $phone4 = null;

    /**
     * QA #32: "Shared phone number" ticked: a phone another client already has (spouse, parent and
     * child, company and owner) is allowed. Not a client field.
     */
    public bool $sharedPhoneOk = false;

    #[Assert\Callback]
    public function validateName(ExecutionContextInterface $context): void
    {
        if ($this->firstName === null && $this->lastName === null && $this->preferredName === null) {
            $context->buildViolation('Enter a first name, last name or preferred name.')->atPath('firstName')->addViolation();
        }
    }

    /** The edit form shows phones as 604-285-8200 (audit fix 34181b0). */
    public static function fromEntity(object $entity): static
    {
        $data = parent::fromEntity($entity);
        foreach (['phone1', 'phone2', 'phone3', 'phone4'] as $property) {
            if ($data->{$property} !== null) {
                $data->{$property} = ContactFormat::phone($data->{$property});
            }
        }

        return $data;
    }

    /** A phone is stored as its digits (text that is not a phone as typed). */
    protected function toEntityValue(string $property, ?string $value): mixed
    {
        return str_starts_with($property, 'phone') ? ContactFormat::normalizePhone($value) : $value;
    }
}
