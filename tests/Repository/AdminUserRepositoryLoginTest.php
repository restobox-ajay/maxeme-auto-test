<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\AdminUser;
use App\Repository\AdminUserRepository;
use App\Tests\DoctrineIntegrationTestCase;

/**
 * #886: staff sign in by email ONLY. Matching username too let account A take a username equal to
 * account B's email, making the login identifier ambiguous (wrong-account sign-in).
 */
final class AdminUserRepositoryLoginTest extends DoctrineIntegrationTestCase
{
    private function user(string $email, ?string $username): AdminUser
    {
        $user = (new AdminUser())->setEmail($email)->setPassword('x')->setRoles(['ROLE_ADMIN']);
        $user->setUsername($username);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    public function testAnExistingUserStillLogsInByEmailInAnyCase(): void
    {
        $user = $this->user('ann@example.test', 'ann');
        $repo = self::getContainer()->get(AdminUserRepository::class);

        self::assertSame($user, $repo->loadUserByIdentifier('ann@example.test'));
        self::assertSame($user, $repo->loadUserByIdentifier('  ANN@Example.Test '));
    }

    public function testAUsernameIsNotALoginIdentifier(): void
    {
        $this->user('ann@example.test', 'ann');
        $repo = self::getContainer()->get(AdminUserRepository::class);

        self::assertNull($repo->loadUserByIdentifier('ann'));
        self::assertNull($repo->loadUserByIdentifier('ANN'));
    }

    public function testAUsernameEqualToSomeoneElsesEmailCannotHijackThatLogin(): void
    {
        // The attacker's row comes FIRST, so a query matching username too would return it.
        $this->user('mallory@example.test', 'boss@example.test');
        $victim = $this->user('boss@example.test', 'boss');
        $repo = self::getContainer()->get(AdminUserRepository::class);

        self::assertSame($victim, $repo->loadUserByIdentifier('boss@example.test'));
    }
}
