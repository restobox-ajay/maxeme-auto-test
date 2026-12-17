<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Schedule;

use App\Maxeme\Dto\AppointmentData;
use App\Maxeme\Entity\Appointment;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\Vehicle;
use App\Tests\Maxeme\Concurrency\ConcurrencyTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** #932: booking or editing an appointment with an unreadable start re-renders the form (422 + message), never a 500. */
final class AppointmentFormUnreadableStartTest extends ConcurrencyTestCase
{
    /** @return iterable<string, array{0: string}> */
    public static function unreadable(): iterable
    {
        yield 'exponent' => ['1e5'];
        yield 'text date' => ['abc-01-01'];
        yield 'prose' => ['5 Jan 99999'];
        yield 'arabic digits' => ['٢٠٢٧-٠١-٠١ ٠٩:٠٠:٠٠'];
        yield 'day 32' => ['2027-12-32 09:00:00'];
        yield 'markup' => ['"><script>alert(1)</script>'];
    }

    #[DataProvider('unreadable')]
    public function testNewAppointmentWithAnUnreadableStartIs422WithAMessage(string $start): void
    {
        [$client, $vehicle] = $this->clientAndVehicle();
        $this->post(sprintf('/admin/clients/%d/appointments/new', $client->getId()), $this->fields($vehicle, $start));

        $this->assertRefusedForm($start);
        self::assertSame(0, (int) $this->other->fetchOne('SELECT COUNT(*) FROM maxeme_appointment'));
    }

    #[DataProvider('unreadable')]
    public function testEditingAnAppointmentWithAnUnreadableStartIs422WithAMessage(string $start): void
    {
        [$client, $vehicle] = $this->clientAndVehicle();
        $appointment = new Appointment($client, $vehicle, new \DateTimeImmutable('2027-01-05 17:00:00'), new \DateTimeImmutable('2027-01-05 18:00:00'));
        $this->em->persist($appointment);
        $this->em->flush();

        $this->post(sprintf('/admin/appointments/%d/edit', $appointment->getId()), $this->fields($vehicle, $start));

        $this->assertRefusedForm($start);
    }

    public function testTheStartLabelOnlyShowsARealDateAndTime(): void
    {
        $data = new AppointmentData();
        self::assertNull($data->startLabel());
        $data->start = '2027-01-05 17:05:00';
        self::assertSame('2027-01-05 5:05 PM', $data->startLabel());
        self::assertSame('2027-01-05', $data->startDay());
        foreach (['1e5', 'abc-01-01', '5 Jan 99999', '2027-02-30 10:00:00', '2027-01-05 25:00:00', ''] as $bad) {
            $data->start = $bad;
            self::assertNull($data->startLabel(), $bad);
            self::assertNull($data->startDay(), $bad);
        }
    }

    /** @return array{0: Client, 1: Vehicle} */
    private function clientAndVehicle(): array
    {
        $client = (new Client())->setFirstName('Ann')->setLastName('Lee');
        $vehicle = (new Vehicle($client))->setYear(2018)->setManufacturer('Mazda')->setModel('3');
        $this->em->persist($client);
        $this->em->persist($vehicle);
        $this->em->flush();

        return [$client, $vehicle];
    }

    /** @return array<string, string> */
    private function fields(Vehicle $vehicle, string $start): array
    {
        return ['type' => 'repair', 'vehicle_id' => (string) $vehicle->getId(), 'start' => $start, 'end' => '2027-01-05 10:00:00', 'repair_order_id' => ''];
    }

    private function assertRefusedForm(string $start): void
    {
        $response = $this->browser->getResponse();
        self::assertSame(422, $response->getStatusCode(), $start);
        // A date-shaped but impossible start (day 32) is refused one step earlier by the global input gate
        // (#930, "is not a real date or time"); every other unreadable start reaches the form's own message.
        $content = (string) $response->getContent();
        self::assertTrue(
            str_contains($content, 'Pick a start time from the calendar.') || str_contains($content, 'is not a real date or time.'),
            "a refusal message for $start",
        );
        self::assertStringNotContainsString('<script>alert(1)', (string) $response->getContent(), 'the raw text is escaped');
    }
}
