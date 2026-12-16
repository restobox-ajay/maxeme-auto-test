<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Concurrency;

use App\Maxeme\Enum\RepairOrderStatus;
use App\Maxeme\Entity\DeclinedWork;
use App\Maxeme\Entity\RepairOrderJob;

/** #828: declined work is claimed atomically on add-back and the subtotal is recalculated. */
final class DeclinedWorkAddBackRaceTest extends ConcurrencyTestCase
{
    public function testTheSameDeclinedItemAddedBackTwiceFromTheSamePageIsAddedOnce(): void
    {
        [$ro, $declined] = $this->repairOrderWithDeclinedWork();
        $version = (int) $this->other->fetchOne('SELECT version FROM maxeme_declined_work WHERE id = ?', [$declined->getId()]);

        // The other request adds it back (to this repair order) and commits right after this one read it.
        $this->afterNextLoadOf(DeclinedWork::class, fn () => $this->other->executeStatement('UPDATE maxeme_declined_work SET carried_to_id = ?, carried_at = ?, version = version + 1 WHERE id = ?', [$ro->getId(), '2026-12-01 10:00:00', $declined->getId()]));

        $this->post(sprintf('/admin/repair-orders/%d/declined-work/%d/add', $ro->getId(), $declined->getId()), ['version' => $version]);

        self::assertSame(409, $this->browser->getResponse()->getStatusCode());
        self::assertSame(1, (int) $this->other->fetchOne('SELECT COUNT(*) FROM maxeme_repair_order_job WHERE repair_order_id = ?', [$ro->getId()]), 'the item was not billed a second time');
    }

    public function testTheSameDeclinedItemAddedToTwoRepairOrdersIsBilledOnce(): void
    {
        [$ro, $declined] = $this->repairOrderWithDeclinedWork();
        $second = $this->repairOrder(RepairOrderStatus::Authorized, $ro->getVehicle());
        $version = (int) $this->other->fetchOne('SELECT version FROM maxeme_declined_work WHERE id = ?', [$declined->getId()]);

        $this->post(sprintf('/admin/repair-orders/%d/declined-work/%d/add', $ro->getId(), $declined->getId()), ['version' => $version]);
        self::assertSame(200, $this->browser->getResponse()->getStatusCode());
        $this->post(sprintf('/admin/repair-orders/%d/declined-work/%d/add', $second->getId(), $declined->getId()), ['version' => $version]);

        self::assertSame(409, $this->browser->getResponse()->getStatusCode());
        self::assertSame(0, (int) $this->other->fetchOne("SELECT COUNT(*) FROM maxeme_repair_order_job WHERE repair_order_id = ? AND name = 'Wipers'", [$second->getId()]), 'billed on the first repair order only');
        self::assertSame($ro->getId(), (int) $this->other->fetchOne('SELECT carried_to_id FROM maxeme_declined_work WHERE id = ?', [$declined->getId()]));
    }

    public function testAddingBackWithoutAVersionIsRefused(): void
    {
        [$ro, $declined] = $this->repairOrderWithDeclinedWork();

        $this->post(sprintf('/admin/repair-orders/%d/declined-work/%d/add', $ro->getId(), $declined->getId()), []);

        self::assertSame(409, $this->browser->getResponse()->getStatusCode());
        self::assertNull($this->other->fetchOne('SELECT carried_to_id FROM maxeme_declined_work WHERE id = ?', [$declined->getId()]));
    }

    public function testAddBackRecalculatesTheSubtotalWhenAnotherRequestAddedAServiceMeanwhile(): void
    {
        [$ro, $declined] = $this->repairOrderWithDeclinedWork();
        $version = (int) $this->other->fetchOne('SELECT version FROM maxeme_declined_work WHERE id = ?', [$declined->getId()]);
        $this->other->executeStatement('PRAGMA busy_timeout = 300');
        // Meanwhile another request puts a $50.00 service on the repair order, right after this one loaded
        // the repair order's services. With the lock held it cannot (it waits and fails); without, it lands.
        $this->afterNextLoadOf(RepairOrderJob::class, function () use ($ro): void {
            try {
                $this->other->executeStatement("INSERT INTO maxeme_repair_order_job (repair_order_id, name, quantity, price, position, work_status) VALUES (?, 'Meanwhile', '1.00', '50.00', 5, 'not_started')", [$ro->getId()]);
                $this->other->executeStatement('UPDATE maxeme_repair_order SET version = version + 1 WHERE id = ?', [$ro->getId()]);
            } catch (\Throwable) {
                // the repair order is locked by the add-back in progress: it has to wait its turn
            }
        });

        $this->post(sprintf('/admin/repair-orders/%d/declined-work/%d/add', $ro->getId(), $declined->getId()), ['version' => $version]);

        self::assertSame(200, $this->browser->getResponse()->getStatusCode(), (string) $this->browser->getResponse()->getContent());
        $lines = (float) $this->other->fetchOne('SELECT SUM(CAST(quantity AS REAL) * CAST(price AS REAL)) FROM maxeme_repair_order_job WHERE repair_order_id = ?', [$ro->getId()]);
        self::assertEqualsWithDelta($lines, (float) $this->other->fetchOne('SELECT subtotal FROM maxeme_repair_order WHERE id = ?', [$ro->getId()]), 0.001, 'the displayed subtotal equals the lines');
        self::assertGreaterThanOrEqual(120.0, $lines);
    }
}
