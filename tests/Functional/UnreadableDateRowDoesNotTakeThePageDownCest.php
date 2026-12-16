<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Entity\AdminUser;
use App\Maxeme\Entity\Appointment;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\Vehicle;
use App\Service\AppSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Tests\Support\FunctionalTester;

/**
 * The read side of #796: one stored datetime Doctrine cannot parse ("10000-01-01 ...") used to throw
 * ConversionException and abort the WHOLE request, so a single poisoned row took down the repair
 * order list, edit page, work order, client page and calendar. App\Doctrine\Type\TolerantDateTimeImmutableType
 * clamps it instead. The rows here are written with raw SQL, the way an import or a sync (which
 * bypasses the front gate and the writer) would leave them.
 *
 * Not vacuous: with the type unregistered, these same requests answer HTTP 500 (ConversionException).
 */
final class UnreadableDateRowDoesNotTakeThePageDownCest
{
    private Client $client;
    private RepairOrder $repairOrder;

    public function _before(FunctionalTester $I): void
    {
        $I->grabService(AppSettings::class)->clearCache();

        $hasher = $I->grabService(UserPasswordHasherInterface::class);
        $admin = (new AdminUser())->setEmail('poison-row-' . uniqid() . '@example.test');
        $admin->setRoles(['ROLE_TECH_SUPPORT']);
        $admin->setPassword($hasher->hashPassword($admin, 'test-password-123'));
        $I->haveInRepository($admin);

        $this->client = (new Client())->setFirstName('Poison')->setLastName('Row');
        $I->haveInRepository($this->client);
        $vehicle = new Vehicle($this->client);
        $I->haveInRepository($vehicle);

        $this->repairOrder = new RepairOrder(5, 7);
        $this->repairOrder->setCustomer($this->client, $vehicle);
        $I->haveInRepository($this->repairOrder);
        $start = new \DateTimeImmutable('+7 days');
        $appointment = new Appointment($this->client, $vehicle, $start, $start->modify('+1 hour'));
        $appointment->attachTo($this->repairOrder);
        $I->haveInRepository($appointment);

        $I->amLoggedInAs($admin, 'admin');
        $I->haveHttpHeader('Host', 'admin.localhost');
    }

    private function poison(FunctionalTester $I, string $sql): void
    {
        $em = $I->grabService(EntityManagerInterface::class);
        $em->clear();
        $em->getConnection()->executeStatement($sql);
    }

    public function anAppointmentEndInYear10000DoesNotBreakTheRepairOrderList(FunctionalTester $I): void
    {
        $this->poison($I, "UPDATE maxeme_appointment SET end_time = '10000-01-01 06:00:00'");

        $I->amOnPage('/admin/repair-orders');

        $I->seeResponseCodeIs(200);
    }

    public function thePoisonedRowDoesNotBreakTheEditWorkOrderClientAndCalendarPagesEither(FunctionalTester $I): void
    {
        $this->poison($I, "UPDATE maxeme_appointment SET end_time = '10000-01-01 06:00:00'");

        foreach (['/admin/repair-orders/' . $this->repairOrder->getId() . '/edit', '/admin/clients/' . $this->client->getId(), '/admin/appointments'] as $url) {
            $I->amOnPage($url);
            $I->seeResponseCodeIs(200);
        }
    }

    /** RepairOrder::$createdOn is a non-nullable \DateTimeImmutable: the fallback must be a date, never null. */
    public function aBadValueInANonNullableColumnIsClampedNotNulled(FunctionalTester $I): void
    {
        $this->poison($I, "UPDATE maxeme_repair_order SET created_on = '10000-01-01 06:00:00'");

        $I->amOnPage('/admin/repair-orders');
        $I->seeResponseCodeIs(200);

        $em = $I->grabService(EntityManagerInterface::class);
        $em->clear();
        $loaded = $em->find(RepairOrder::class, $this->repairOrder->getId());
        $I->assertSame('9999-12-31 23:59:59', $loaded->getCreatedOn()->format('Y-m-d H:i:s'));
    }

    public function aNormalValueStillConvertsExactly(FunctionalTester $I): void
    {
        $this->poison($I, "UPDATE maxeme_repair_order SET created_on = '2024-03-05 08:09:10'");

        $em = $I->grabService(EntityManagerInterface::class);
        $loaded = $em->find(RepairOrder::class, $this->repairOrder->getId());
        $I->assertSame('2024-03-05 08:09:10', $loaded->getCreatedOn()->format('Y-m-d H:i:s'));
    }
}
