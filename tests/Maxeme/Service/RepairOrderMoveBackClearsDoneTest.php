<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\RepairOrderJob;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Maxeme\Enum\WorkStatus;
use App\Maxeme\Service\RepairOrderStatusChange;
use App\Tests\DoctrineIntegrationTestCase;

/** QA 844: moving a card back before the work clears the Done marks completing set, so Cancelled is not wrongly refused. */
final class RepairOrderMoveBackClearsDoneTest extends DoctrineIntegrationTestCase
{
    private RepairOrder $repairOrder;
    private RepairOrderJob $job;

    protected function setUp(): void
    {
        parent::setUp();
        $client = (new Client())->setFirstName('Dan')->setLastName('Kovac');
        $this->repairOrder = new RepairOrder(5, 7);
        $this->repairOrder->setCustomer($client, null);
        $this->job = (new RepairOrderJob($this->repairOrder))->setName('Brake pads');
        $this->repairOrder->replaceJobs([$this->job]);
        foreach ([$client, $this->repairOrder, $this->job] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
    }

    public function testBoardMoveBackClearsDoneAndCancelledIsAllowed(): void
    {
        $changes = self::getContainer()->get(RepairOrderStatusChange::class);
        $changes->move($this->repairOrder, RepairOrderStatus::Completed);
        self::assertSame(WorkStatus::Done, $this->job->getWorkStatus(), 'completing marks the service Done');

        $changes->move($this->repairOrder, RepairOrderStatus::EstimateBeingBuilt, true);
        self::assertSame(WorkStatus::NotStarted, $this->job->getWorkStatus());
        self::assertNull($changes->confirmationFor($this->repairOrder, RepairOrderStatus::Cancelled), 'no work done, so Cancelled is allowed');
    }

    public function testMovingBackIntoTheWorkMarksItInProgress(): void
    {
        $this->repairOrder->setStatus(RepairOrderStatus::Completed);
        $this->repairOrder->setStatus(RepairOrderStatus::InProgress);
        self::assertSame(WorkStatus::InProgress, $this->job->getWorkStatus());
    }

    public function testCancellingACompletedOneKeepsItsDoneMarksAndStaysRefused(): void
    {
        $this->repairOrder->setStatus(RepairOrderStatus::Completed);
        $this->expectException(\DomainException::class);
        self::getContainer()->get(RepairOrderStatusChange::class)->confirmationFor($this->repairOrder, RepairOrderStatus::Cancelled);
    }
}
