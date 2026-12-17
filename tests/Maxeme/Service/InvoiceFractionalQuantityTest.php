<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Entity\AppSetting;
use App\Entity\ProductCore;
use App\Maxeme\Dto\InvoiceData;
use App\Maxeme\Entity\Appointment;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\ServiceItem;
use App\Maxeme\Entity\TaxRate;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Service\InvoiceService;
use App\Maxeme\Service\RecordWriter;
use App\Service\AppSettings;
use App\Tests\DoctrineIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

/**
 * #926: the appointment invoice builder takes fractional quantities (1.5 hours, 0.25 of a litre) and stores
 * and totals them like a repair order line does. It used to cast the box to an int, so 1.5 became 1
 * (and a later fix refused it, against the owner's decision).
 */
final class InvoiceFractionalQuantityTest extends DoctrineIntegrationTestCase
{
    private InvoiceService $invoices;
    private Client $client;
    private Vehicle $vehicle;
    private ServiceItem $service;
    private ProductCore $part;

    protected function setUp(): void
    {
        parent::setUp();

        $timezone = $this->em->getRepository(AppSetting::class)->findOneBy(['settingKey' => AppSettings::TIMEZONE_KEY])
            ?? (new AppSetting())->setSettingKey(AppSettings::TIMEZONE_KEY)->setName('Timezone');
        $timezone->setSettingValue('America/Vancouver');
        $this->client = (new Client())->setFirstName('Dan')->setLastName('Kovac');
        $this->vehicle = (new Vehicle($this->client))->setYear(2016)->setManufacturer('Honda')->setModel('Civic')->setMileage('100000');
        $this->service = (new ServiceItem())->setName('Diagnostics')->setPrice('10.00');
        $this->part = (new ProductCore())->setSku('OIL-1')->setName('Oil')->setCostPrice('1.000000')->setDefaultPrice('10.000000');
        array_map($this->em->persist(...), [$timezone, $this->client, $this->vehicle, $this->service, $this->part, new TaxRate(TaxRate::GST, 'GST', 5), new TaxRate(TaxRate::PST, 'PST', 7)]);
        $this->em->flush();
        self::getContainer()->get(AppSettings::class)->clearCache();

        $this->invoices = self::getContainer()->get(InvoiceService::class);
    }

    public function testAServiceOfOneAndAHalfAtTenDollarsIsStoredAsOneAndAHalfAndTotalsFifteen(): void
    {
        $invoice = $this->saved([['type' => 'Services', 'id' => $this->service->getId(), 'name' => 'Diagnostics', 'quantity' => '1.5', 'price' => '10.00']]);

        $line = $invoice->getTopServiceLines()[0];
        self::assertSame(1.5, (float) $line->getQuantity());
        self::assertSame(1500, $line->totalCents());
        self::assertSame('15.00', $invoice->getSubtotal());

        $this->em->clear();
        $reloaded = $this->em->find(Invoice::class, $invoice->getId());
        self::assertSame(1.5, (float) $reloaded->getTopServiceLines()[0]->getQuantity(), 'survives a reload');
    }

    public function testAStandalonePartOfOneAndAHalfIsStoredAsOneAndAHalfAndTotalsFifteen(): void
    {
        $invoice = $this->saved([['type' => 'Parts', 'id' => $this->part->getId(), 'name' => 'Oil', 'quantity' => '1.5', 'price' => '10.00']]);

        $part = $invoice->getStandalonePartLines()[0];
        self::assertSame(1.5, (float) $part->getQuantity());
        self::assertSame(1500, $part->totalCents());
        self::assertSame('15.00', $invoice->getSubtotal());

        $this->em->clear();
        $reloaded = $this->em->find(Invoice::class, $invoice->getId());
        self::assertSame(1.5, (float) $reloaded->getStandalonePartLines()[0]->getQuantity(), 'survives a reload');
        self::assertSame(1500, $reloaded->getStandalonePartLines()[0]->totalCents());
    }

    /** @return iterable<string, array{string}> */
    public static function accepted(): iterable
    {
        foreach (['1', '1.5', '0.25', '0.01', '12.75', '99', '99.00'] as $quantity) {
            yield $quantity => [$quantity];
        }
    }

    #[DataProvider('accepted')]
    public function testRealQuantitiesPassValidation(string $quantity): void
    {
        self::assertSame([], $this->errorsFor($quantity));
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        foreach (['abc', '1e2', '1E2', '-1', '-0.5', '0', '0.00', '', '100', '99.01', '1.234', '1,5', '0x1A', 'NaN', '1 5', '$5'] as $quantity) {
            yield sprintf('"%s"', $quantity) => [$quantity];
        }
    }

    #[DataProvider('refused')]
    public function testGarbageNegativeAndOutOfRangeQuantitiesAreStillRefused(string $quantity): void
    {
        self::assertNotSame([], $this->errorsFor($quantity), sprintf('"%s" must be refused', $quantity));
    }

    public function testATamperedQuantityArrayIsRefusedNotCastToOne(): void
    {
        $data = InvoiceData::fromRequest(new Request(request: ['items' => [['type' => 'Services', 'id' => $this->service->getId(), 'name' => 'Diagnostics', 'quantity' => ['1'], 'price' => '10.00']]]));

        self::assertNotSame([], self::getContainer()->get(RecordWriter::class)->validate($data));
    }

    /** @return array<string, string> */
    private function errorsFor(string $quantity): array
    {
        $data = InvoiceData::fromRequest(new Request(request: ['items' => [['type' => 'Services', 'id' => $this->service->getId(), 'name' => 'Diagnostics', 'quantity' => $quantity, 'price' => '10.00']]]));

        return self::getContainer()->get(RecordWriter::class)->validate($data);
    }

    /** @param list<array<string, mixed>> $items */
    private function saved(array $items): Invoice
    {
        $appointment = new Appointment($this->client, $this->vehicle, new \DateTimeImmutable('2026-10-02 16:00:00'), new \DateTimeImmutable('2026-10-02 18:00:00'));
        $this->em->persist($appointment);
        $this->em->flush();
        $invoice = $this->invoices->forAppointment($appointment);
        $data = InvoiceData::fromRequest(new Request(request: ['vehicle_mileage' => '150000', 'gst' => '5', 'pst' => '7', 'items' => $items]));
        self::assertSame([], self::getContainer()->get(RecordWriter::class)->validate($data));
        $this->invoices->save($invoice, $data);

        return $invoice;
    }
}
