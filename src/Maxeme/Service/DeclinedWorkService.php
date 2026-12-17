<?php

declare(strict_types=1);

namespace App\Maxeme\Service;

use App\Maxeme\Accounting\RepairOrderCalculator;
use App\Maxeme\Concurrency\StaleVersionException;
use App\Maxeme\Concurrency\VersionGuard;
use App\Maxeme\Entity\DeclinedWork;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\RepairOrderJob;
use App\Maxeme\Entity\RepairOrderJobLine;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Maxeme\Enum\ServiceLineType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * QA #46: declined work kept, and added back. Declining copies the service into DeclinedWork (the
 * caller takes it off the repair order, or leaves it on a quote declined whole); adding back puts it
 * on a repair order of the same vehicle as it was, with its lines, and marks it done.
 * Both are logged by the entity diff (HistorySentence 'DeclinedWork').
 */
final class DeclinedWorkService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ServiceLineBuilder $lineBuilder,
        private readonly RepairOrderCalculator $calculator,
        private readonly VersionGuard $versions,
        private readonly \App\Maxeme\Accounting\RepairOrderTaxFreezer $taxFreezer,
    ) {
    }

    /** Keeps $job as declined work of $repairOrder (not flushed). */
    public function keep(RepairOrderJob $job, RepairOrder $repairOrder, ?string $reason = null): DeclinedWork
    {
        $declined = DeclinedWork::ofJob($job, $repairOrder, $reason);
        $this->entityManager->persist($declined);

        return $declined;
    }

    /**
     * QA #25: the customer said no to the work added after approving the quote. The added services
     * move to declined work; what was approved stands (an RO set back to Pending on Estimate for the
     * change returns to Authorized). Not flushed. Returns the names declined.
     *
     * @return list<string>
     */
    public function declineAdded(RepairOrder $repairOrder, string $reason): array
    {
        $added = $repairOrder->getAddedJobs();
        if ($added === [] || $repairOrder->isLocked() || $repairOrder->getStatus() === RepairOrderStatus::Cancelled) {
            throw new \DomainException('There is no added work waiting on the customer.');
        }
        foreach ($added as $job) {
            $this->keep($job, $repairOrder, 'Added work declined: ' . $reason);
        }
        $repairOrder->replaceJobs(array_values(array_filter($repairOrder->getJobs(), static fn (RepairOrderJob $job): bool => $job->isApproved())));
        $this->calculator->apply($repairOrder);
        if ($repairOrder->isAtEstimate()) {
            $repairOrder->setStatus(RepairOrderStatus::Authorized);
        }
        $repairOrder->touch();

        return array_map(static fn (RepairOrderJob $job): string => $job->getName(), $added);
    }

    /**
     * Puts $declined back on $repairOrder as a service; flushed.
     *
     * #828: the declined item is claimed by its version under one lock (VersionGuard), together with the
     * repair order it lands on, so the same item cannot be added twice (to one repair order or to two of
     * the vehicle): the second request is refused as stale. The repair order is re-read once the lock is
     * held and its totals are recalculated from its lines after the add.
     *
     * @param mixed $expectedVersion the declined work's version the request read (a blank or missing one is refused)
     *
     * @throws \DomainException        when it cannot be added to this repair order
     * @throws StaleVersionException when the declined work changed (was added back) since the request read it
     */
    public function addBack(DeclinedWork $declined, RepairOrder $repairOrder, mixed $expectedVersion): RepairOrderJob
    {
        $version = VersionGuard::expected($expectedVersion, sprintf('"%s"', $declined->getName()));

        return $this->versions->run(
            [[$declined, $version], [$repairOrder, null]],
            fn (): RepairOrderJob => $this->putBack($declined, $repairOrder),
            what: sprintf('"%s"', $declined->getName()),
        );
    }

    private function putBack(DeclinedWork $declined, RepairOrder $repairOrder): RepairOrderJob
    {
        if ($repairOrder->isLocked() || $repairOrder->getStatus() === RepairOrderStatus::Cancelled) {
            throw new \DomainException(sprintf('This repair order is %s: declined work is added to an open one.', $repairOrder->getStatus()->label()));
        }
        $from = $declined->getRepairOrder();
        if ($from !== $repairOrder && ($repairOrder->getVehicle() === null || $from->getVehicle() !== $repairOrder->getVehicle())) {
            throw new \DomainException('Declined work is added back only to a repair order for the same vehicle.');
        }
        $declined->carryTo($repairOrder);

        $job = new RepairOrderJob($repairOrder);
        $service = $declined->getService();
        $job->setService($service !== null && $service->isActive() ? $service : null)
            ->setName($declined->getName())
            ->setQuantity($declined->getQuantity())
            ->setPrice($declined->getPrice());
        // Line by line, so a part or labour item deleted since is left out instead of blocking the rest.
        $lines = [];
        foreach ($declined->lineData() as $row) {
            $built = $this->lineBuilder->build([], [$row], static fn (ServiceLineType $type): RepairOrderJobLine => new RepairOrderJobLine($job, $type));
            $lines = [...$lines, ...$built['lines']];
        }
        $job->replaceLines($lines);
        $this->taxFreezer->freeze($job, null);
        $repairOrder->replaceJobs([...$repairOrder->getJobs(), $job]);
        $this->calculator->apply($repairOrder);
        $repairOrder->touch();

        return $job;
    }
}
