<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Concurrency;

use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Enum\RepairOrderStatus;

/** #798: two "Issue invoice" posts from the same page issue one invoice. */
final class IssueInvoiceRaceTest extends ConcurrencyTestCase
{
    public function testTwoIssueInvoicePostsFromTheSamePageIssueOnlyOneInvoice(): void
    {
        $ro = $this->repairOrder(RepairOrderStatus::Completed);
        $version = $this->versionOf($ro);

        $this->post(sprintf('/admin/repair-orders/%d/invoices', $ro->getId()), ['version' => $version, 'confirmed' => '1']);
        self::assertSame(302, $this->browser->getResponse()->getStatusCode());
        // The second click of the same page (or a parallel POST that read the same state). confirmed=1 stands for
        // "its own pre-check, made before the first committed, saw no invoice": the pre-check is not what protects.
        $this->post(sprintf('/admin/repair-orders/%d/invoices', $ro->getId()), ['version' => $version, 'confirmed' => '1']);

        self::assertSame(1, (int) $this->other->fetchOne('SELECT COUNT(*) FROM maxeme_invoice'), 'exactly one invoice for the repair order');
        self::assertStringContainsString('submit again', $this->flashes('error'));
    }

    public function testIssueInvoiceFromAPageThatWasChangedMeanwhileIsRefused(): void
    {
        $ro = $this->repairOrder(RepairOrderStatus::Completed);
        $version = $this->versionOf($ro);

        // Another request changes the repair order right after this one read it.
        $this->afterNextLoadOf(RepairOrder::class, fn () => $this->other->executeStatement('UPDATE maxeme_repair_order SET version = version + 1 WHERE id = ?', [$ro->getId()]));
        $this->post(sprintf('/admin/repair-orders/%d/invoices', $ro->getId()), ['version' => $version]);

        self::assertSame(0, (int) $this->other->fetchOne('SELECT COUNT(*) FROM maxeme_invoice'), 'nothing was invoiced from the stale page');
        self::assertStringContainsString('submit again', $this->flashes('error'));
    }

    public function testIssueInvoiceWithoutAVersionIsRefused(): void
    {
        $ro = $this->repairOrder(RepairOrderStatus::Completed);

        $this->post(sprintf('/admin/repair-orders/%d/invoices', $ro->getId()), ['version' => '']);

        self::assertSame(0, (int) $this->other->fetchOne('SELECT COUNT(*) FROM maxeme_invoice'));
    }
}
