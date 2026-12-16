<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\PaymentType;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\RepairOrderJob;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Maxeme\Service\InvoicePayments;
use App\Maxeme\Service\RepairOrderInvoicing;

/** Builds a repair order and its invoices for the accounting tests (no tax: totals are the line sums). */
trait InvoicingFixtures
{
    private function paymentType(string $name = 'Cash'): PaymentType
    {
        $type = (new PaymentType())->setName($name);
        $this->em->persist($type);
        $this->em->flush();

        return $type;
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $jobs name, quantity, price per unit
     */
    private function repairOrder(array $jobs, RepairOrderStatus $status = RepairOrderStatus::Completed): RepairOrder
    {
        $repairOrder = new RepairOrder(0, 0);
        $built = [];
        $total = 0;
        foreach ($jobs as [$name, $quantity, $price]) {
            $job = (new RepairOrderJob($repairOrder))->setName($name)->setQuantity($quantity)->setPrice($price);
            $built[] = $job;
            $total += $job->getAmountCents();
        }
        $repairOrder->replaceJobs($built);
        $repairOrder->setTotals(\App\Maxeme\Accounting\Money::fromCents($total), '0.00', '0.00', '0.00', \App\Maxeme\Accounting\Money::fromCents($total));
        $repairOrder->setStatus($status);
        $this->em->persist($repairOrder);
        $this->em->flush();

        return $repairOrder;
    }

    /** @param array<string, float>|null $pick */
    private function issue(RepairOrder $repairOrder, ?array $pick = null): Invoice
    {
        return self::getContainer()->get(RepairOrderInvoicing::class)->issue($repairOrder, $pick);
    }

    private function pay(Invoice $invoice, string $amount, ?string $paidAt = null): void
    {
        self::getContainer()->get(InvoicePayments::class)->save($invoice, null, $this->paymentType('Cash ' . uniqid()), $amount, new \DateTimeImmutable($paidAt ?? 'now'), null);
    }
}
