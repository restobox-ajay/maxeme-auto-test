<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\AdminUser;
use App\Tests\DoctrineIntegrationTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * #878: is /admin/login throttled (security.yaml firewalls.admin.login_throttling: 5 attempts per
 * 2 minutes, keyed by IP + username)? Drives the real firewall and limiter end to end, with a fixed
 * client IP (a remote probe through a rotating proxy cannot tell, which is why the findings disagreed).
 */
final class AdminLoginThrottlingTest extends DoctrineIntegrationTestCase
{
    private const PASSWORD = 'Correct-horse-battery-1';

    private function staff(string $email): void
    {
        $user = (new AdminUser())->setEmail($email)->setRoles(['ROLE_SUPER_ADMIN']);
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $this->em->persist($user);
        $this->em->flush();
    }

    private function client(string $ip): KernelBrowser
    {
        $client = self::getContainer()->get('test.client');
        $client->setServerParameters(['HTTP_HOST' => 'admin.localhost', 'REMOTE_ADDR' => $ip]);

        return $client;
    }

    /** @return string the page the attempt ended on (its text, after any redirect) */
    private function attempt(KernelBrowser $client, string $email, string $password): string
    {
        $crawler = $client->request('GET', '/admin/login');
        $token = (string) $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $client->request('POST', '/admin/login', ['_csrf_token' => $token, '_username' => $email, '_password' => $password]);
        if ($client->getResponse()->isRedirection()) {
            $client->followRedirect();
        }

        return $client->getResponse()->getContent() ?: '';
    }

    public function testTheSixthWrongAttemptForOneUsernameIsRefusedAndBlocksTheRightPasswordToo(): void
    {
        $email = 'throttle-' . bin2hex(random_bytes(4)) . '@example.test';
        $this->staff($email);
        $client = $this->client('203.0.113.' . random_int(1, 250));

        for ($i = 1; $i <= 5; ++$i) {
            $page = $this->attempt($client, $email, 'wrong-' . $i);
            self::assertStringNotContainsString('Too many failed login attempts', $page, "attempt $i is still allowed");
        }

        $sixth = $this->attempt($client, $email, 'wrong-6');
        self::assertStringContainsString('Too many failed login attempts', $sixth, 'the 6th failed attempt inside 2 minutes must be throttled');

        // The correct password does not get through while the limit is hit.
        $seventh = $this->attempt($client, $email, self::PASSWORD);
        self::assertStringContainsString('Too many failed login attempts', $seventh);
        self::assertStringNotContainsString('Calendar', $seventh);
    }

    public function testAnotherUsernameFromTheSameIpIsNotLockedOutByThePerUsernameLimit(): void
    {
        $locked = 'locked-' . bin2hex(random_bytes(4)) . '@example.test';
        $other = 'other-' . bin2hex(random_bytes(4)) . '@example.test';
        $this->staff($locked);
        $this->staff($other);
        $client = $this->client('198.51.100.' . random_int(1, 250));

        for ($i = 0; $i < 6; ++$i) {
            $this->attempt($client, $locked, 'wrong-' . $i);
        }

        $page = $this->attempt($client, $other, 'wrong-once');
        self::assertStringNotContainsString('Too many failed login attempts', $page);
    }

    public function testTheSameUsernameFromAnotherIpIsKeyedSeparately(): void
    {
        $email = 'keyed-' . bin2hex(random_bytes(4)) . '@example.test';
        $this->staff($email);

        $first = $this->client('192.0.2.' . random_int(1, 120));
        for ($i = 0; $i < 6; ++$i) {
            $this->attempt($first, $email, 'wrong-' . $i);
        }

        $second = $this->client('192.0.2.' . random_int(130, 250));
        $page = $this->attempt($second, $email, 'wrong-once');
        self::assertStringNotContainsString('Too many failed login attempts', $page);
    }
}
