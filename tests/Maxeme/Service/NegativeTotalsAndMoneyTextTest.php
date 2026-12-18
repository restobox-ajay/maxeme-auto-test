<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Entity\AdminUser;
use App\Entity\AppSetting;
use App\Maxeme\Dto\InvoiceData;
use App\Maxeme\Dto\RepairOrderForm;
use App\Maxeme\Entity\Appointment;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\TaxRate;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Security\StaffRole;
use App\Maxeme\Service\InvoiceService;
use App\Maxeme\Service\RecordWriter;
use App\Maxeme\Service\RepairOrderWriter;
use App\Service\AppSettings;
use App\Tests\DoctrineIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * #632: migrated data has refund invoices with a negative total and negative (prepayment) lines, and prices
 * typed "1,250.00" or "$80". A total that is negative only because of negative lines is allowed (a negative
 * invoice is not a bug, #862), taxed negative; a discount still can't be more than the work it comes off.
 * Money text is read in one place (FormattedInput) on the invoice builder and the repair order form.
 */
final class NegativeTotalsAndMoneyTextTest extends DoctrineIntegrationTestCase
{
    private InvoiceService $invoices;
    private RepairOrderWriter $writer;
    private Client $client;
    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = (new AdminUser())->setEmail('super@example.invalid')->setPassword('x')->setRoles([StaffRole::SuperAdmin->value]);
        $timezone = $this->em->getRepository(AppSetting::class)->findOneBy(['settingKey' => AppSettings::TIMEZONE_KEY])
            ?? (new AppSetting())->setSettingKey(AppSettings::TIMEZONE_KEY)->setName('Timezone');
        $timezone->setSettingValue('America/Vancouver');
        $this->client = (new Client())->setFirstName('Dan')->setLastName('Kovac');
        $this->vehicle = (new Vehicle($this->client))->setYear(2016)->setManufacturer('Honda')->setModel('Civic')->setMileage('100000');
        array_map($this->em->persist(...), [$admin, $timezone, $this->client, $this->vehicle, new TaxRate(TaxRate::GST, 'GST', 5), new TaxRate(TaxRate::PST, 'PST', 7)]);
        $this->em->flush();
        self::getContainer()->get(AppSettings::class)->clearCache();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'admin', $admin->getRoles()));

        $this->invoices = self::getContainer()->get(InvoiceService::class);
        $this->writer = self::getContainer()->get(RepairOrderWriter::class);
    }

    // ── Invoice builder ──────────────────────────────────────────────────────────────────

    public function testARefundInvoiceWithANegativeLineSavesWithANegativeTotalTaxedNegative(): void
    {
        $invoice = $this->savedInvoice([['type' => 'Services', 'name' => 'LED HIGH BEAM REFUND', 'quantity' => '1', 'price' => '-100.00']]);

        self::assertSame('-100.00', $invoice->getSubtotal());
        self::assertSame('-5.00', $invoice->getGstAmount());
        self::assertSame('-7.00', $invoice->getPstAmount());
        self::assertSame('-112.00', $invoice->getTotalPrice());
    }

    public function testNegativeTaxRoundsHalfAwayFromZeroLikePositiveTax(): void
    {
        $refund = $this->savedInvoice([['type' => 'Services', 'name' => 'Refund', 'quantity' => '1', 'price' => '-0.50']]);
        $charge = $this->savedInvoice([['type' => 'Services', 'name' => 'Charge', 'quantity' => '1', 'price' => '0.50']]);

        self::assertSame('0.03', $charge->getGstAmount());
        self::assertSame('-0.03', $refund->getGstAmount());
        self::assertSame('-0.04', $refund->getPstAmount());
        self::assertSame('0.04', $charge->getPstAmount());
    }

    public function testAPrepaymentLineBesideChargedWorkNetsOut(): void
    {
        $invoice = $this->savedInvoice([
            ['type' => 'Services', 'name' => 'Brake job', 'quantity' => '1', 'price' => '100.00'],
            ['type' => 'Services', 'name' => 'Prepayment', 'quantity' => '1', 'price' => '-11607.14'],
        ]);

        self::assertSame('-11507.14', $invoice->getSubtotal());
    }

    public function testADiscountCannotTakeTheTotalBelowZeroEvenWhenNegativeLinesAreAllowed(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage("A discount can't be more than the subtotal");
        $this->savedInvoice([['type' => 'Services', 'name' => 'Work', 'quantity' => '1', 'price' => '100.00']], '-150.00');
    }

    public function testADiscountOnAnAlreadyNegativeInvoiceIsRefused(): void
    {
        $this->expectException(\DomainException::class);
        $this->savedInvoice([['type' => 'Services', 'name' => 'Refund', 'quantity' => '1', 'price' => '-100.00']], '-10.00');
    }

    /** @return iterable<string, array{string, string}> */
    public static function typedMoney(): iterable
    {
        yield '"$80"' => ['$80', '80.00'];
        yield '"1,250.00"' => ['1,250.00', '1250.00'];
        yield '"$1,250.00"' => ['$1,250.00', '1250.00'];
        yield '" $ 80 "' => [' $ 80 ', '80.00'];
        yield '"-$5"' => ['-$5', '-5.00'];
        yield '"$-5"' => ['$-5', '-5.00'];
    }

    #[DataProvider('typedMoney')]
    public function testTypedMoneyIsAcceptedOnTheInvoiceBuilder(string $typed, string $stored): void
    {
        self::assertSame([], $this->invoiceErrors($typed), sprintf('"%s" is an amount', $typed));
        $invoice = $this->savedInvoice([['type' => 'Services', 'name' => 'Work', 'quantity' => '1', 'price' => $typed]]);
        self::assertSame($stored, $invoice->getSubtotal());
    }

    /** @return iterable<string, array{string}> */
    public static function junk(): iterable
    {
        foreach (['abc', '1e3', '1E3', '$', '--5', '$$5', '1,25', '1,2345.00', '5$', '$5,', '0x10', '1.234'] as $typed) {
            yield sprintf('"%s"', $typed) => [$typed];
        }
    }

    #[DataProvider('junk')]
    public function testJunkIsStillRefusedOnTheInvoiceBuilder(string $typed): void
    {
        self::assertNotSame([], $this->invoiceErrors($typed), sprintf('"%s" is not an amount', $typed));
    }

    // ── Repair order ─────────────────────────────────────────────────────────────────────

    public function testARefundRepairOrderWithANegativeServiceSavesWithANegativeTotal(): void
    {
        $repairOrder = $this->newRepairOrder([['name' => 'LED HIGH BEAM REFUND', 'price' => '-100.00', 'quantity' => '1']]);

        self::assertSame('-100.00', $repairOrder->getSubtotal());
        self::assertSame('-5.00', $repairOrder->getGst());
        self::assertSame('-7.00', $repairOrder->getPst());
        self::assertSame('-112.00', $repairOrder->getTotal());
    }

    public function testADiscountOnARepairOrderStillCannotExceedThePositiveWork(): void
    {
        $errors = $this->saveRepairOrder(['jobs' => [['name' => 'Work', 'price' => '100.00', 'quantity' => '1']], 'charges' => [['kind' => 'discount', 'label' => 'Goodwill', 'amount' => '150.00']]]);
        self::assertArrayHasKey('charges', $errors);

        $errors = $this->saveRepairOrder(['jobs' => [['name' => 'Refund', 'price' => '-100.00', 'quantity' => '1']], 'charges' => [['kind' => 'discount', 'label' => 'Goodwill', 'amount' => '10.00']]]);
        self::assertArrayHasKey('charges', $errors, 'a discount on a refund has no positive work to come off');
    }

    /** @return iterable<string, array{string, string}> */
    public static function typedRoMoney(): iterable
    {
        yield '"$80"' => ['$80', '80.00'];
        yield '"1,250.00"' => ['1,250.00', '1250.00'];
        yield '"$1,250.00"' => ['$1,250.00', '1250.00'];
    }

    #[DataProvider('typedRoMoney')]
    public function testTypedMoneyIsAcceptedOnTheRepairOrderForm(string $typed, string $stored): void
    {
        $repairOrder = $this->newRepairOrder([['name' => 'Work', 'price' => $typed, 'quantity' => '1']]);
        self::assertSame($stored, $repairOrder->getSubtotal());
    }

    #[DataProvider('junk')]
    public function testJunkIsStillRefusedOnTheRepairOrderForm(string $typed): void
    {
        $errors = $this->saveRepairOrder(['jobs' => [['name' => 'Work', 'price' => $typed, 'quantity' => '1']]]);
        self::assertNotSame([], $errors, sprintf('"%s" is not an amount', $typed));
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────

    /** @return array<string, string> */
    private function invoiceErrors(string $price): array
    {
        $data = InvoiceData::fromRequest(new Request(request: ['items' => [['type' => 'Services', 'name' => 'Work', 'quantity' => '1', 'price' => $price]]]));

        return self::getContainer()->get(RecordWriter::class)->validate($data);
    }

    /** @param list<array<string, mixed>> $items */
    private function savedInvoice(array $items, string $discount = '0'): Invoice
    {
        $appointment = new Appointment($this->client, $this->vehicle, new \DateTimeImmutable('2026-10-02 16:00:00'), new \DateTimeImmutable('2026-10-02 18:00:00'));
        $this->em->persist($appointment);
        $this->em->flush();
        $invoice = $this->invoices->forAppointment($appointment);
        $data = InvoiceData::fromRequest(new Request(request: ['vehicle_mileage' => '150000', 'gst' => '5', 'pst' => '7', 'discount_amount' => $discount, 'items' => $items]));
        self::assertSame([], self::getContainer()->get(RecordWriter::class)->validate($data));
        $this->invoices->save($invoice, $data);

        return $invoice;
    }

    /** @param array<string, mixed> $extra @return array<string, string> */
    private function saveRepairOrder(array $extra, ?RepairOrder $repairOrder = null): array
    {
        $form = RepairOrderForm::fromRequest(Request::create('/admin/repair-orders/new', 'POST', [
            'status' => 'estimate_being_built',
            'client_id' => (string) $this->client->getId(),
            'vehicle_id' => (string) $this->vehicle->getId(),
            'gst_rate' => '5',
            'pst_rate' => '7',
        ] + $extra));

        return $this->writer->save($repairOrder ?? $this->writer->start(null), $form);
    }

    /** @param list<array<string, string>> $jobs */
    private function newRepairOrder(array $jobs): RepairOrder
    {
        $repairOrder = $this->writer->start(null);
        $errors = $this->saveRepairOrder(['jobs' => $jobs], $repairOrder);
        self::assertSame([], $errors);

        return $repairOrder;
    }
}
