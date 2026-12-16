<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Entity\AdminUser;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\Vehicle;
use App\Service\AppSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Tests\Support\FunctionalTester;

/**
 * The #796/#818/#832 cluster: an appointment start accepted up to 9999-12-31 plus a legal duration
 * made an end in year 10000, which SQLite stores but Doctrine cannot read back, so every page that
 * lists the row answered HTTP 500. The front gate (App\EventSubscriber\InputGateSubscriber) refuses
 * the out-of-range date before any controller runs; these drive the real routes to prove it.
 *
 * Each refusal test asserts two things: the response is a refusal AND nothing was persisted
 * (a count of appointments after the request, not a look at the response text alone).
 */
final class AppointmentDateGateCest
{
    private Client $client;
    private Vehicle $vehicle;

    public function _before(FunctionalTester $I): void
    {
        $I->grabService(AppSettings::class)->clearCache();

        $hasher = $I->grabService(UserPasswordHasherInterface::class);
        $admin = (new AdminUser())->setEmail('date-gate-' . uniqid() . '@example.test');
        $admin->setRoles(['ROLE_TECH_SUPPORT']);
        $admin->setPassword($hasher->hashPassword($admin, 'test-password-123'));
        $I->haveInRepository($admin);

        $this->client = (new Client())->setFirstName('Gate')->setLastName('Tester');
        $I->haveInRepository($this->client);
        $this->vehicle = new Vehicle($this->client);
        $I->haveInRepository($this->vehicle);

        $I->amLoggedInAs($admin, 'admin');
        $I->haveHttpHeader('Host', 'admin.localhost');
    }

    private function token(FunctionalTester $I): string
    {
        $I->amOnPage('/admin/repair-orders/new?id=' . $this->client->getId() . '&vehicle=' . $this->vehicle->getId());
        $I->seeResponseCodeIsSuccessful();

        return $I->grabAttributeFrom('input[name="_token"]', 'value');
    }

    /** @return array<string, mixed> a repair order post carrying one appointment row */
    private function repairOrderPost(string $token, string $start, string $duration, ?string $promised = null): array
    {
        return [
            '_token' => $token,
            'client_id' => (string) $this->client->getId(),
            'vehicle_id' => (string) $this->vehicle->getId(),
            'gst_rate' => '5',
            'pst_rate' => '7',
            'appointments' => [['start' => $start, 'duration' => $duration, 'promised' => $promised ?? '']],
        ];
    }

    private function appointmentCount(FunctionalTester $I): int
    {
        return (int) $I->grabService(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM maxeme_appointment');
    }

    /** (Full literals: a bare '2100' would be coerced to a number by the column's NUMERIC affinity and match everything.) Any stored appointment time beyond year 9999 (or before 2000) is the unreadable-row bug. */
    private function outOfRangeRows(FunctionalTester $I): int
    {
        return (int) $I->grabService(EntityManagerInterface::class)->getConnection()
            ->fetchOne("SELECT COUNT(*) FROM maxeme_appointment WHERE start_time >= '2100-01-01 00:00:00' OR end_time >= '2100-01-01 00:00:00' OR start_time < '2000-01-01 00:00:00'");
    }

    /** (a) The exact live bug: start 9999-12-31 23:00 plus a legal 2 h. */
    public function aStartAtTheEndOfYear9999WithALegalDurationIsRefusedAndNothingIsStored(FunctionalTester $I): void
    {
        $token = $this->token($I);
        $before = $this->appointmentCount($I);

        $I->haveHttpHeader('Accept', 'application/json');
        $I->sendAjaxPostRequest('/admin/repair-orders/new?id=' . $this->client->getId() . '&vehicle=' . $this->vehicle->getId(), $this->repairOrderPost($token, '9999-12-31T23:00', '2'));

        $I->seeResponseCodeIs(422);
        $I->assertSame($before, $this->appointmentCount($I));
        $I->assertSame(0, $this->outOfRangeRows($I));
    }

    /** (a, second door) The calendar's own booking form posts start and end directly. */
    public function theCalendarFormRefusesAnEndInYear10000AndStoresNothing(FunctionalTester $I): void
    {
        $token = $this->token($I);
        $before = $this->appointmentCount($I);

        $I->haveHttpHeader('Accept', 'application/json');
        $I->sendAjaxPostRequest('/admin/clients/' . $this->client->getId() . '/appointments/new', [
            '_token' => $token,
            'type' => 'other',
            'start' => '9999-12-31 23:00:00',
            'end' => '10000-01-01 01:00:00',
        ]);

        $I->seeResponseCodeIs(422);
        $I->assertSame($before, $this->appointmentCount($I));
        $I->assertSame(0, $this->outOfRangeRows($I));
    }

    /** (b) A literal five-digit-year date is refused at the gate. */
    public function aLiteralYear10000StartIsRefusedAtTheGate(FunctionalTester $I): void
    {
        $token = $this->token($I);
        $before = $this->appointmentCount($I);

        $I->haveHttpHeader('Accept', 'application/json');
        $I->sendAjaxPostRequest('/admin/repair-orders/new?id=' . $this->client->getId() . '&vehicle=' . $this->vehicle->getId(), $this->repairOrderPost($token, '10000-01-01 05:00:00', '1'));

        $I->seeResponseCodeIs(422);
        $I->assertStringContainsString('out of range', $I->grabPageSource());
        $I->assertSame($before, $this->appointmentCount($I));
    }

    /** (c) A pre-2000 start on a scheduling field is refused. */
    public function aPre2000StartOnASchedulingFieldIsRefused(FunctionalTester $I): void
    {
        $token = $this->token($I);
        $before = $this->appointmentCount($I);

        $I->haveHttpHeader('Accept', 'application/json');
        $I->sendAjaxPostRequest('/admin/repair-orders/new?id=' . $this->client->getId() . '&vehicle=' . $this->vehicle->getId(), $this->repairOrderPost($token, '1999-12-31T10:00', '1'));

        // The writer's own "in the past" rule would also refuse 1999 (as a flash on a 200 page), so
        // 422 AND the gate's wording are what prove the range check, not the past check, refused it.
        $I->seeResponseCodeIs(422);
        $I->assertStringContainsString('out of range', $I->grabPageSource());
        $I->assertSame($before, $this->appointmentCount($I));
    }

    /** (c) A promised time is a scheduling field too: year 9999 is refused even with a sane start. */
    public function aPromisedTimeBeyondTheTightRangeIsRefused(FunctionalTester $I): void
    {
        $token = $this->token($I);
        $before = $this->appointmentCount($I);
        $start = (new \DateTimeImmutable('+7 days'))->format('Y-m-d\TH:i');

        $I->haveHttpHeader('Accept', 'application/json');
        $I->sendAjaxPostRequest('/admin/repair-orders/new?id=' . $this->client->getId() . '&vehicle=' . $this->vehicle->getId(), $this->repairOrderPost($token, $start, '1', '9999-12-31T10:00'));

        $I->seeResponseCodeIs(422);
        $I->assertSame($before, $this->appointmentCount($I));
    }

    /** (c) A non-scheduling date param keeps the loose bound: a 2019 filter is NOT false-rejected. */
    public function aBackdatedNonSchedulingDateParamStillPasses(FunctionalTester $I): void
    {
        $I->amOnPage('/admin/repair-orders?date_from=2019-01-01&date_to=2019-12-31');

        $I->seeResponseCodeIsSuccessful();
    }

    /** (c) ...but the loose bound still stops a value no database can hold. */
    public function aNonSchedulingDateParamBeyondYear9999IsStillRefused(FunctionalTester $I): void
    {
        $I->haveHttpHeader('Accept', 'application/json');
        $I->amOnPage('/admin/repair-orders?date_from=10000-01-01');

        $I->seeResponseCodeIs(422);
    }

    /** (d) A normal appointment next week, one hour, saves end to end. */
    public function aNormalAppointmentNextWeekStillSaves(FunctionalTester $I): void
    {
        $token = $this->token($I);
        $before = $this->appointmentCount($I);
        $start = (new \DateTimeImmutable('+7 days'))->setTime(10, 0)->format('Y-m-d\TH:i');

        $I->sendAjaxPostRequest('/admin/repair-orders/new?id=' . $this->client->getId() . '&vehicle=' . $this->vehicle->getId(), $this->repairOrderPost($token, $start, '1'));

        $I->assertSame($before + 1, $this->appointmentCount($I));
        $I->assertSame(0, $this->outOfRangeRows($I));
    }
}
