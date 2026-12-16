<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Entity\AdminUser;
use App\Maxeme\Entity\Appointment;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\Vehicle;
use App\Service\AppSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Tests\Support\FunctionalTester;

/**
 * #832 (drag/resize POST /admin/appointments/{id}/time must be as strict as the edit form) and #842
 * (reminder_date had no sane range). Every refusal also asserts the stored row is UNCHANGED, so a
 * 422 that still wrote would not pass.
 */
final class AppointmentTimeAndReminderDateCest
{
    private Client $client;
    private Vehicle $vehicle;
    private Appointment $appointment;
    private string $start;
    private string $end;

    public function _before(FunctionalTester $I): void
    {
        $I->grabService(AppSettings::class)->clearCache();
        $hasher = $I->grabService(UserPasswordHasherInterface::class);
        $admin = (new AdminUser())->setEmail('time-gate-' . uniqid() . '@example.test');
        $admin->setRoles(['ROLE_TECH_SUPPORT']);
        $admin->setPassword($hasher->hashPassword($admin, 'test-password-123'));
        $I->haveInRepository($admin);

        $this->client = (new Client())->setFirstName('Time')->setLastName('Gate');
        $I->haveInRepository($this->client);
        $this->vehicle = new Vehicle($this->client);
        $I->haveInRepository($this->vehicle);
        $when = new \DateTimeImmutable('+10 days 10:00:00', new \DateTimeZone('UTC'));
        $this->appointment = new Appointment($this->client, $this->vehicle, $when, $when->modify('+1 hour'));
        $I->haveInRepository($this->appointment);
        $this->start = $when->format('Y-m-d H:i:s');
        $this->end = $when->modify('+1 hour')->format('Y-m-d H:i:s');

        $I->amLoggedInAs($admin, 'admin');
        $I->haveHttpHeader('Host', 'admin.localhost');
        $I->haveHttpHeader('Accept', 'application/json');
    }

    private function token(FunctionalTester $I): string
    {
        $I->amOnPage('/admin/clients/' . $this->client->getId() . '/reminders/new');
        $I->seeResponseCodeIsSuccessful();

        return $I->grabAttributeFrom('input[name="_token"]', 'value');
    }

    /** @return array{string, string} the stored times, as text */
    private function stored(FunctionalTester $I): array
    {
        $row = $I->grabService(EntityManagerInterface::class)->getConnection()
            ->fetchAssociative('SELECT start_time, end_time FROM maxeme_appointment WHERE id = ?', [$this->appointment->getId()]);

        return [(string) $row['start_time'], (string) $row['end_time']];
    }

    /** @param array<string, string> $post */
    private function move(FunctionalTester $I, array $post): void
    {
        $I->sendAjaxPostRequest('/admin/appointments/' . $this->appointment->getId() . '/time', ['_token' => $this->token($I)] + $post);
    }

    /** @return array<string, array{array<string, string>}> */
    private function refusedMoves(): array
    {
        $ok = (new \DateTimeImmutable('+10 days 10:00:00', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        return [
            'empty start and end' => [['start' => '', 'end' => '']],
            'start and end missing' => [[]],
            'end missing' => [['start' => $ok]],
            'free-form tomorrow' => [['start' => 'tomorrow', 'end' => '+2 days']],
            'epoch form' => [['start' => '@1900000000', 'end' => '@1900003600']],
            'rollover 2028-02-30' => [['start' => '2028-02-30 10:00:00', 'end' => '2028-02-30 11:00:00']],
            'one second span' => [['start' => $ok, 'end' => (new \DateTimeImmutable($ok))->modify('+1 second')->format('Y-m-d H:i:s')]],
            'ten year span' => [['start' => $ok, 'end' => (new \DateTimeImmutable($ok))->modify('+10 years')->format('Y-m-d H:i:s')]],
            'year 9999' => [['start' => '9999-12-31 22:00:00', 'end' => '9999-12-31 23:00:00']],
            'year 0001' => [['start' => '0001-01-01 10:00:00', 'end' => '0001-01-01 11:00:00']],
        ];
    }

    public function dragAndResizeRefusesEveryBadInputAndChangesNothing(FunctionalTester $I): void
    {
        $before = $this->stored($I);

        foreach ($this->refusedMoves() as $label => [$post]) {
            $this->move($I, $post);
            $I->seeResponseCodeIs(422);
            $I->assertSame($before, $this->stored($I), "'$label' must leave the row untouched");
        }
    }

    public function dragAndResizeStillMovesAnAppointmentToAGoodTime(FunctionalTester $I): void
    {
        $start = (new \DateTimeImmutable('+11 days 14:00:00', new \DateTimeZone('UTC')));
        $this->move($I, ['start' => $start->format('Y-m-d H:i:s'), 'end' => $start->modify('+90 minutes')->format('Y-m-d H:i:s')]);

        $I->seeResponseCodeIsSuccessful();
        $I->assertSame([$start->format('Y-m-d H:i:s'), $start->modify('+90 minutes')->format('Y-m-d H:i:s')], $this->stored($I));
    }

    private function reminderCount(FunctionalTester $I): int
    {
        return (int) $I->grabService(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM maxeme_reminder');
    }

    /** @return list<array{string}> */
    private function badReminderDates(): array
    {
        return [['0001-01-01'], ['1969-12-31'], ['1999-12-31'], ['9999-12-31'], ['10000-01-01']];
    }

    public function aReminderDateOutsideTheSaneRangeIsRefusedAndNothingIsStored(FunctionalTester $I): void
    {
        $count = $this->reminderCount($I);
        foreach ($this->badReminderDates() as [$date]) {
            $I->sendAjaxPostRequest('/admin/clients/' . $this->client->getId() . '/reminders/new', [
                '_token' => $this->token($I),
                'vehicle_id' => (string) $this->vehicle->getId(),
                'reminder_date' => $date,
            ]);
            $I->seeResponseCodeIs(422);
            $I->assertSame($count, $this->reminderCount($I), "reminder_date $date must not be stored");
        }
    }

    public function aNormalReminderDateStillSaves(FunctionalTester $I): void
    {
        $count = $this->reminderCount($I);
        $I->sendAjaxPostRequest('/admin/clients/' . $this->client->getId() . '/reminders/new', [
            '_token' => $this->token($I),
            'vehicle_id' => (string) $this->vehicle->getId(),
            'reminder_date' => (new \DateTimeImmutable('+3 months'))->format('Y-m-d'),
        ]);

        $I->assertSame($count + 1, $this->reminderCount($I));
    }
}
