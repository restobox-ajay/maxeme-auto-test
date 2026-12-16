<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Controller;

use App\Entity\AdminUser;
use App\Maxeme\Controller\ReminderController;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\Reminder;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Enum\ReminderStatus;
use App\Maxeme\Security\StaffRole;
use App\Tests\DoctrineIntegrationTestCase;
use App\Tests\Maxeme\Support\CallsControllers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/** #840: the delay reason is capped and cleaned like every other note. */
final class ReminderControllerTest extends DoctrineIntegrationTestCase
{
    use CallsControllers;

    private Reminder $reminder;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = (new AdminUser())->setEmail('super@example.invalid')->setPassword('x')->setRoles([StaffRole::SuperAdmin->value]);
        $client = (new Client())->setFirstName('Dan')->setLastName('Kovac');
        $vehicle = (new Vehicle($client))->setYear(2016)->setManufacturer('Honda')->setModel('Civic');
        $this->reminder = new Reminder($client, $vehicle, null, 'Oil change', new \DateTimeImmutable('2026-12-01'));
        array_map($this->em->persist(...), [$admin, $client, $vehicle, $this->reminder]);
        $this->em->flush();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'admin', $admin->getRoles()));
    }

    private function delay(mixed $note): Response
    {
        $request = $this->requestWithSession('POST', '/admin/reminders/1/status', ['status' => 'delayed', 'note' => $note, 'version' => (string) $this->reminder->getVersion()]);

        return self::getContainer()->get(ReminderController::class)->status($this->reminder, $request, self::getContainer()->get(\App\Maxeme\Concurrency\VersionGuard::class));
    }

    public function testANineHundredThousandCharacterDelayReasonIsRefusedAndNotStored(): void
    {
        $response = $this->delay(str_repeat('x', 900000));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(ReminderStatus::New, $this->reminder->getStatus());
        self::assertNull($this->reminder->getDelayNote());
    }

    public function testInvalidUtf8AndArraysAreRefused(): void
    {
        self::assertSame(422, $this->delay("ZZ \xff\xfe bad")->getStatusCode());
        self::assertSame(422, $this->delay(['a'])->getStatusCode());
        self::assertNull($this->reminder->getDelayNote());
    }

    public function testNulBytesAreStrippedFromAGoodReason(): void
    {
        self::assertSame(200, $this->delay("Parts\0 arrive Monday")->getStatusCode());
        self::assertSame('Parts arrive Monday', $this->reminder->getDelayNote());
    }
}
