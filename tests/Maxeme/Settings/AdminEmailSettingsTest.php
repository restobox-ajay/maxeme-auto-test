<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Settings;

use App\Entity\AdminUser;
use App\Maxeme\Dto\AccountIdentityRequest;
use App\Maxeme\Dto\StaffAccountRequest;
use App\Maxeme\Security\StaffRole;
use App\Maxeme\Settings\AdminEmailSettings;
use App\Tests\DoctrineIntegrationTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** #848: an admin email the mailer would reject is refused before it is stored. */
final class AdminEmailSettingsTest extends DoctrineIntegrationTestCase
{
    private AdminEmailSettings $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = (new AdminUser())->setEmail('super@example.invalid')->setPassword('x')->setRoles([StaffRole::SuperAdmin->value]);
        $this->em->persist($admin);
        $this->em->flush();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'admin', $admin->getRoles()));
        $this->settings = self::getContainer()->get(AdminEmailSettings::class);
    }

    public function testConsecutiveDotsAreRefusedAndNothingIsStored(): void
    {
        $error = $this->settings->save('ops..team@example.com');

        self::assertSame('"ops..team@example.com" is not a valid email address.', $error);
        self::assertSame('', $this->settings->adminEmail());
    }

    public function testOneBadAddressInAListRefusesTheWholeSave(): void
    {
        self::assertNotNull($this->settings->save('good@example.com, bad..one@example.com'));
        self::assertSame('', $this->settings->adminEmail());
    }

    public function testGoodAddressesAreStored(): void
    {
        self::assertNull($this->settings->save('Ops@Example.com; owner@example.com'));
        self::assertSame('ops@example.com, owner@example.com', $this->settings->adminEmail());
    }

    public function testTheStaffEmailFieldUsesTheSameRule(): void
    {
        $validator = self::getContainer()->get(ValidatorInterface::class);
        $account = new StaffAccountRequest();
        $account->email = 'a..b@example.com';
        $account->username = 'abc';
        $account->firstName = 'A';
        $account->lastName = 'B';
        $paths = array_map(static fn ($violation) => $violation->getPropertyPath(), iterator_to_array($validator->validate($account)));

        self::assertContains('email', $paths);
    }
}
