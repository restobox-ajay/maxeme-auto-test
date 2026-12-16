<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Service\Dashboard;
use App\Tests\DoctrineIntegrationTestCase;

/** Task 820: the Dashboard's owed figure and unpaid rows are balances due, not invoice totals. */
final class DashboardOwedTest extends DoctrineIntegrationTestCase
{
    use InvoicingFixtures;

    public function testAPartPaidInvoiceOwesItsBalanceNotItsTotal(): void
    {
        $partPaid = $this->issue($this->repairOrder([['Brakes', '1', '1000.00']]));
        $this->pay($partPaid, '400.00');
        $untouched = $this->issue($this->repairOrder([['Oil change', '1', '100.00']]));

        $dashboard = self::getContainer()->get(Dashboard::class)->build(true);

        self::assertSame(2, $dashboard['unpaidCount']);
        self::assertSame(700.0, $dashboard['owed'], '600.00 + 100.00, not 1,100.00');
        self::assertSame('600.00', $dashboard['balances'][$partPaid->getId()]);
        self::assertSame('100.00', $dashboard['balances'][$untouched->getId()]);
    }
}
