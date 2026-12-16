<?php

declare(strict_types=1);

namespace App\Maxeme\Dto;

use App\Entity\AdminUser;
use App\Maxeme\Validation\Formatted;
use App\Maxeme\Validation\MailerAddress;
use App\Maxeme\Validation\Param;
use App\Maxeme\Validation\InputRule;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * What every staff-account form edits: the two login names, the person's name and (where the form
 * shows it) the phone number. Uniqueness is checked against the database by StaffAccountService,
 * which is why it is not a constraint here.
 */
abstract class AccountIdentityRequest
{
    #[Assert\NotBlank(message: 'Email is required.')]
    #[Assert\Email(message: 'Enter a valid email address.')]
    #[MailerAddress]
    #[Assert\Length(max: 180)]
    public string $email = '';

    #[Assert\NotBlank(message: 'Username is required.')]
    #[Assert\Length(min: 2, max: 180)]
    #[Assert\Regex(pattern: '/^\S+$/u', message: 'Username cannot contain spaces.')]
    // #890: and no control, zero-width or bidi character, or any other invisible one, in a name people type to log in.
    #[Assert\Regex(pattern: '/^[^\p{C}\p{Z}]+$/u', message: 'Username can only have visible characters (no spaces, control or invisible characters).')]
    public string $username = '';

    #[Assert\NotBlank(message: 'First name is required.')]
    #[Assert\Length(max: 120)]
    public string $firstName = '';

    #[Assert\NotBlank(message: 'Last name is required.')]
    #[Assert\Length(max: 120)]
    public string $lastName = '';

    /** Optional. */
    #[Assert\Length(max: 40)]
    #[Formatted(InputRule::Phone)]
    public string $phoneNumber = '';

    /** The posted email, username, names and phone (a form without a phone box leaves it blank). */
    protected function fillIdentity(Request $request): void
    {
        // Param::string(): a field posted as an array reads as blank (and fails its rule), never a 400.
        $this->email = trim(Param::string($request, 'email'));
        $this->username = trim(Param::string($request, 'username'));
        $this->firstName = trim(Param::string($request, 'first_name'));
        $this->lastName = trim(Param::string($request, 'last_name'));
        $this->phoneNumber = trim(Param::string($request, 'phone_number'));
    }

    /** The account's current values, for the form's first display. */
    protected function fillFromUser(AdminUser $user): void
    {
        $this->email = $user->getEmail();
        $this->username = (string) $user->getUsername();
        $this->firstName = (string) $user->getFirstName();
        $this->lastName = (string) $user->getLastName();
        $this->phoneNumber = (string) $user->getPhoneNumber();
    }
}
