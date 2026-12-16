<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Controller\PaymentTypeController;
use App\Maxeme\Repository\PaymentTypeRepository;
use App\Maxeme\Service\InvoicePayments;
use App\Tests\DoctrineIntegrationTestCase;

/** Task 866: a payment type is archived (soft delete), never deleted. */
final class PaymentTypeArchiveTest extends DoctrineIntegrationTestCase
{
    use InvoicingFixtures;

    public function testThereIsNoDeleteRouteOnlyArchiveAndRestore(): void
    {
        $router = self::getContainer()->get('router');

        self::assertNull($router->getRouteCollection()->get('maxeme_settings_payment_type_delete'), 'a payment type cannot be deleted');
        self::assertNotNull($router->getRouteCollection()->get('maxeme_settings_payment_type_archive'));
        self::assertNotNull($router->getRouteCollection()->get('maxeme_settings_payment_type_restore'));
    }

    public function testAnArchivedTypeIsNotOfferedButItsPaymentsAndTheReportKeepIt(): void
    {
        $invoice = $this->issue($this->repairOrder([['Brakes', '1', '1000.00']]));
        $cash = $this->paymentType('Cash');
        $debit = $this->paymentType('Debit');
        $payments = self::getContainer()->get(InvoicePayments::class);
        $payments->save($invoice, null, $cash, '300.00', new \DateTimeImmutable(), null);

        $controller = self::getContainer()->get(PaymentTypeController::class);
        $response = $controller->archivePaymentType($cash);
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($cash->isActive());

        $types = self::getContainer()->get(PaymentTypeRepository::class);
        self::assertNotContains($cash, $types->findActive(), 'hidden from the new-payment pickers');
        self::assertContains($cash, $types->findAllOrdered(), 'still listed in settings and the reports');
        self::assertSame($cash, $payments->of($invoice)[0]->getPaymentType(), 'the payment keeps its type');
        self::assertSame(30000, $payments->methodsByInvoice([$invoice])[$invoice->getId()][0]['cents']);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('switched off');
        $payments->save($invoice, null, $cash, '10.00', new \DateTimeImmutable(), null);
    }

    public function testRestoreOffersItAgain(): void
    {
        $cash = $this->paymentType('Cash');
        $controller = self::getContainer()->get(PaymentTypeController::class);
        $controller->archivePaymentType($cash);
        $controller->restorePaymentType($cash);

        self::assertContains($cash, self::getContainer()->get(PaymentTypeRepository::class)->findActive());
    }
}
