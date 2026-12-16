<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Entity\AppSetting;
use App\Maxeme\Dto\InvoiceData;
use App\Maxeme\Entity\Appointment;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\ServiceItem;
use App\Maxeme\Entity\TaxRate;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Enum\InvoiceSaveIntent;
use App\Maxeme\Service\InvoiceService;
use App\Service\AppSettings;
use App\Tests\DoctrineIntegrationTestCase;
use Symfony\Component\HttpFoundation\Request;

/** An invoice is like paper: saving it again after Settings > Tax Rates changed keeps the rates it was made with. */
final class InvoiceKeepsItsRatesTest extends DoctrineIntegrationTestCase
{
    private InvoiceService $invoices;
    private Client $client;
    private Vehicle $vehicle;
    private ServiceItem $service;
    private TaxRate $gst;
    private TaxRate $pst;

    protected function setUp(): void
    {
        parent::setUp();

        $timezone = $this->em->getRepository(AppSetting::class)->findOneBy(['settingKey' => AppSettings::TIMEZONE_KEY])
            ?? (new AppSetting())->setSettingKey(AppSettings::TIMEZONE_KEY)->setName('Timezone');
        $timezone->setSettingValue('America/Vancouver');
        $this->client = (new Client())->setFirstName('Dan')->setLastName('Kovac');
        $this->vehicle = (new Vehicle($this->client))->setYear(2016)->setManufacturer('Honda')->setModel('Civic')->setMileage('100000');
        $this->service = (new ServiceItem())->setName('Oil change')->setPrice('100.00');
        $this->gst = new TaxRate(TaxRate::GST, 'GST', 5);
        $this->pst = new TaxRate(TaxRate::PST, 'PST', 7);
        array_map($this->em->persist(...), [$timezone, $this->client, $this->vehicle, $this->service, $this->gst, $this->pst]);
        $this->em->flush();
        self::getContainer()->get(AppSettings::class)->clearCache();

        $this->invoices = self::getContainer()->get(InvoiceService::class);
    }

    public function testResavingAnInvoiceAfterTheRatesChangedKeepsItsRatesAndTotals(): void
    {
        $invoice = $this->saved(5, 7);
        $before = [$invoice->getSalesTax(), $invoice->getTotalPrice()];
        self::assertSame(['12.00', '112.00'], $before);

        $this->changeSettingsRates(6, 8);
        $this->save($invoice, 5, 7);

        self::assertSame([5, 7], [$invoice->getGstRate(), $invoice->getPstRate()]);
        self::assertSame($before, [$invoice->getSalesTax(), $invoice->getTotalPrice()]);
    }

    public function testTheBuildersFormPostingTheCurrentSettingsRateDoesNotRetaxAnOldInvoice(): void
    {
        $invoice = $this->saved(5, 7);
        $this->changeSettingsRates(6, 8);

        // The page's GST / PST boxes step between 0 and the Settings rate, so a re-save posts the new one.
        $this->save($invoice, 6, 8);

        self::assertSame([5, 7], [$invoice->getGstRate(), $invoice->getPstRate()]);
        self::assertSame('112.00', $invoice->getTotalPrice());
    }

    public function testANewInvoiceTakesTheCurrentSettingsRates(): void
    {
        $this->changeSettingsRates(6, 8);

        $invoice = $this->saved(6, 8);

        self::assertSame([6, 8], [$invoice->getGstRate(), $invoice->getPstRate()]);
        self::assertSame('114.00', $invoice->getTotalPrice());
    }

    public function testSwitchingGstOffGivesNoGst(): void
    {
        $invoice = $this->saved(5, 7);
        $this->changeSettingsRates(6, 8);

        $this->save($invoice, 0, 7);

        self::assertSame([0, 7], [$invoice->getGstRate(), $invoice->getPstRate()]);
        self::assertSame('7.00', $invoice->getSalesTax());
    }

    /**
     * Off stores 0, so the rate to come back to is the repair order's own (Invoice::forRepairOrder copied it);
     * never today's Settings. Only an invoice with neither a rate nor a repair order falls back to Settings.
     */
    public function testSwitchingGstBackOnRestoresTheRepairOrdersRateNotSettings(): void
    {
        $repairOrder = new RepairOrder(5, 7);
        $invoice = Invoice::forRepairOrder($repairOrder);
        $this->em->persist($repairOrder);
        $this->save($invoice, 5, 7);
        $this->changeSettingsRates(6, 8);

        $this->save($invoice, 0, 7);
        self::assertSame(0, $invoice->getGstRate());

        $this->save($invoice, 6, 8);
        self::assertSame([5, 7], [$invoice->getGstRate(), $invoice->getPstRate()]);
    }

    private function changeSettingsRates(int $gst, int $pst): void
    {
        $this->gst->setRate($gst);
        $this->pst->setRate($pst);
        $this->em->flush();
        self::getContainer()->get(AppSettings::class)->clearCache();
    }

    private function saved(int $gst, int $pst): Invoice
    {
        $appointment = new Appointment($this->client, $this->vehicle, new \DateTimeImmutable('2026-10-02 16:00:00'), new \DateTimeImmutable('2026-10-02 18:00:00'));
        $this->em->persist($appointment);
        $this->em->flush();
        $invoice = $this->invoices->forAppointment($appointment);
        $this->save($invoice, $gst, $pst);

        return $invoice;
    }

    private function save(Invoice $invoice, int $gst, int $pst): void
    {
        $this->invoices->save($invoice, InvoiceData::fromRequest(new Request(request: [
            'vehicle_mileage' => '150000',
            'gst' => (string) $gst,
            'pst' => (string) $pst,
            'items' => [
                ['type' => 'Services', 'id' => $this->service->getId(), 'name' => 'Oil change', 'quantity' => '1', 'price' => '100.00'],
            ],
        ])), InvoiceSaveIntent::Save);
    }
}
