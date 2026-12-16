<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Concurrency;

use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Enum\RepairOrderStatus;

/** #800: approve and decline race: one decision is recorded. */
final class QuoteDecisionRaceTest extends ConcurrencyTestCase
{
    public function testDeclineAfterAnotherRequestApprovedTheQuoteIsRefused(): void
    {
        $ro = $this->repairOrder(RepairOrderStatus::EstimateApproval);
        $version = $this->versionOf($ro);

        // The other request approves the quote and commits right after this (decline) request read the repair order.
        $this->afterNextLoadOf(RepairOrder::class, fn () => $this->other->executeStatement("UPDATE maxeme_repair_order SET status = 'authorized', quote_approved_at = '2026-12-01 10:00:00', version = version + 1 WHERE id = ?", [$ro->getId()]));

        $this->post(sprintf('/admin/repair-orders/%d/quote/decision', $ro->getId()), ['decision' => 'decline', 'note' => 'too dear', 'version' => $version]);

        self::assertSame('authorized', $this->other->fetchOne('SELECT status FROM maxeme_repair_order WHERE id = ?', [$ro->getId()]), 'the approval stands, the decline did not cancel it');
        self::assertSame(0, (int) $this->other->fetchOne('SELECT COUNT(*) FROM maxeme_repair_order_note'));
        self::assertSame(0, (int) $this->other->fetchOne('SELECT COUNT(*) FROM maxeme_declined_work'), 'no declined work recorded by the refused decision');
        self::assertStringContainsString('submit again', $this->flashes('error'));
    }

    public function testQuoteDecisionWithoutAVersionIsRefused(): void
    {
        $ro = $this->repairOrder(RepairOrderStatus::EstimateApproval);

        $this->post(sprintf('/admin/repair-orders/%d/quote/decision', $ro->getId()), ['decision' => 'decline', 'note' => 'too dear']);

        self::assertSame('estimate_approval', $this->other->fetchOne('SELECT status FROM maxeme_repair_order WHERE id = ?', [$ro->getId()]));
    }

    public function testApproveThenDeclineWithTheSameVersionOnlyTheFirstIsRecorded(): void
    {
        $ro = $this->repairOrder(RepairOrderStatus::EstimateApproval);
        $version = $this->versionOf($ro);

        $this->post(sprintf('/admin/repair-orders/%d/quote/decision', $ro->getId()), ['decision' => 'approve', 'via' => 'phone', 'version' => $version]);
        $this->post(sprintf('/admin/repair-orders/%d/quote/decision', $ro->getId()), ['decision' => 'decline', 'note' => 'changed my mind', 'version' => $version]);

        self::assertSame('authorized', $this->other->fetchOne('SELECT status FROM maxeme_repair_order WHERE id = ?', [$ro->getId()]));
        self::assertSame(1, (int) $this->other->fetchOne('SELECT COUNT(*) FROM maxeme_repair_order_note'), 'one decision note, not two');
    }
}
