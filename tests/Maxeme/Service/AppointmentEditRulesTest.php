<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Dto\AppointmentData;
use App\Maxeme\Entity\Appointment;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Enum\AppointmentStatus;
use App\Maxeme\Service\AppointmentService;
use App\Tests\DoctrineIntegrationTestCase;

/** QA 834 / 836: the appointment edit path follows the same rules as the status buttons and booking. */
final class AppointmentEditRulesTest extends DoctrineIntegrationTestCase
{
    private AppointmentService $service;
    private Appointment $appointment;
    private RepairOrder $repairOrder;

    protected function setUp(): void
    {
        parent::setUp();
        $client = (new Client())->setFirstName('Dan')->setLastName('Kovac');
        $vehicle = (new Vehicle($client))->setYear(2016)->setManufacturer('Honda')->setModel('Civic')->setMileage('100000');
        $this->appointment = new Appointment($client, $vehicle, new \DateTimeImmutable('2026-10-02 16:00:00'), new \DateTimeImmutable('2026-10-02 18:00:00'));
        $this->repairOrder = new RepairOrder(5, 7);
        $this->repairOrder->setCustomer($client, $vehicle);
        $this->em->persist($client);
        $this->em->persist($vehicle);
        $this->em->persist($this->repairOrder);
        $this->em->persist($this->appointment);
        $this->appointment->attachTo($this->repairOrder);
        $this->em->flush();
        $this->service = self::getContainer()->get(AppointmentService::class);
    }

    private function data(?string $status, ?string $repairOrderId): AppointmentData
    {
        $data = new AppointmentData();
        $data->type = 'repair';
        $data->vehicleId = (string) $this->appointment->getVehicle()->getId();
        $data->start = '2026-10-02 09:00:00';
        $data->end = '2026-10-02 11:00:00';
        $data->repairOrderId = $repairOrderId;
        $data->status = $status;

        return $data;
    }

    private function ro(): string
    {
        return (string) $this->repairOrder->getId();
    }

    public function testNewCannotJumpToCompletedWithoutCheckIn(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('check the vehicle in');
        $this->service->update($this->appointment, $this->data('complete', $this->ro()));
    }

    public function testCompletedCannotGoBackToNew(): void
    {
        $this->appointment->setStatus(AppointmentStatus::InProgress);
        $this->service->update($this->appointment, $this->data('complete', $this->ro()));
        self::assertSame(AppointmentStatus::Complete, $this->appointment->getStatus(), 'checked in first, so completing is allowed');

        try {
            $this->service->update($this->appointment, $this->data('new', $this->ro()));
            self::fail('Completed -> New must be refused.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('cannot be changed', $exception->getMessage());
        }
        self::assertSame(AppointmentStatus::Complete, $this->appointment->getStatus());
        // Re-saving a completed appointment with its status unchanged stays fine.
        $this->service->update($this->appointment, $this->data('complete', $this->ro()));
    }

    public function testRepairAppointmentCannotBeEditedToHaveNoRepairOrder(): void
    {
        try {
            $this->service->update($this->appointment, $this->data(null, null));
            self::fail('An empty repair order on a Repair appointment must be refused.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Choose the repair order', $exception->getMessage());
        }
        self::assertSame($this->repairOrder, $this->appointment->getRepairOrder(), 'the repair order is never orphaned');
    }
}
