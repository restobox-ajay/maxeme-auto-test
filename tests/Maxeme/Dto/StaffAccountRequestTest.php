<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Dto;

use App\Maxeme\Dto\StaffAccountRequest;
use App\Maxeme\Dto\StaffAccountUpdateRequest;
use App\Entity\AdminUser;
use App\Tests\DoctrineIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** #890: password and username rules on Add admin / Edit admin. */
final class StaffAccountRequestTest extends DoctrineIntegrationTestCase
{
    /** @return array<string, string> property path => message */
    private function errors(array $post): array
    {
        $post += ['email' => 'new.admin@example.com', 'username' => 'newadmin', 'first_name' => 'N', 'last_name' => 'A', 'password' => 'good-pass-1', 'password_confirm' => 'good-pass-1', 'roles' => ['admin']];
        $account = StaffAccountRequest::fromRequest(Request::create('/admin/staff', 'POST', $post));
        $errors = [];
        foreach (self::getContainer()->get(ValidatorInterface::class)->validate($account) as $violation) {
            $errors[$violation->getPropertyPath()] ??= $violation->getMessage();
        }

        unset($errors['roles']); // roles are not what is under test

        return $errors;
    }

    public function testAPasswordOverTheHashersLimitIsAValidationErrorNotA500(): void
    {
        $long = str_repeat('a', 4097);
        $errors = $this->errors(['password' => $long, 'password_confirm' => $long]);

        self::assertStringContainsString('at most 4096 bytes', implode(' ', $errors));
    }

    public function testAPasswordAtTheLimitIsAccepted(): void
    {
        $max = str_repeat('a', 4096);

        self::assertSame([], $this->errors(['password' => $max, 'password_confirm' => $max]));
    }

    public function testAWhitespaceOnlyPasswordIsRefused(): void
    {
        foreach (['        ', "\t\t\t\t\t\t\t\t", str_repeat("\u{00A0}", 8), "\u{200B}\u{200B}\u{200B}\u{200B}\u{200B}\u{200B}\u{200B}\u{200B}"] as $blank) {
            $errors = $this->errors(['password' => $blank, 'password_confirm' => $blank]);

            self::assertStringContainsString('only spaces', implode(' ', $errors), json_encode($blank));
        }
    }

    #[DataProvider('badUsernames')]
    public function testUsernamesWithControlOrInvisibleCharactersAreRefused(string $username): void
    {
        self::assertArrayHasKey('username', $this->errors(['username' => $username]), json_encode($username));
    }

    public static function badUsernames(): iterable
    {
        yield 'NUL' => ["adm\0in"];
        yield 'NBSP' => ["adm\u{00A0}in"];
        yield 'RLO' => ["adm\u{202E}in"];
        yield 'zero width' => ["adm\u{200B}in"];
        yield 'newline' => ["adm\nin"];
    }

    public function testAnOrdinaryAndAnAccentedUsernameStillWork(): void
    {
        self::assertSame([], $this->errors(['username' => 'jose.garcia']));
        self::assertSame([], $this->errors(['username' => 'josé_garcía']));
    }

    public function testFieldsPostedAsArraysAreBlankNotA400(): void
    {
        $errors = $this->errors(['username' => ['x'], 'password' => ['y']]);

        self::assertArrayHasKey('username', $errors);
    }

    public function testTheEditFormGetsTheSamePasswordRule(): void
    {
        $long = str_repeat('a', 4097);
        $request = Request::create('/admin/staff/1/edit', 'POST', ['email' => 'a@example.com', 'username' => 'abc', 'first_name' => 'A', 'last_name' => 'B', 'password' => $long, 'password_confirm' => $long, 'roles_shown' => '1', 'roles' => ['admin']]);
        $account = StaffAccountUpdateRequest::fromRequest($request, (new AdminUser())->setEmail('a@example.com'));
        $messages = array_map(static fn ($v) => $v->getMessage(), iterator_to_array(self::getContainer()->get(ValidatorInterface::class)->validate($account)));

        self::assertStringContainsString('4096', implode(' ', $messages));
    }
}
