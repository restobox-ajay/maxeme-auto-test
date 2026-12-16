<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Accounting;

use App\Entity\AdminUser;
use App\Entity\ProductCore;
use App\Maxeme\Dto\RepairOrderForm;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\Labour;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\ServiceItem;
use App\Maxeme\Entity\TaxClass;
use App\Maxeme\Entity\TaxRate;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Security\StaffRole;
use App\Maxeme\Service\RepairOrderInvoicing;
use App\Maxeme\Service\RepairOrderWriter;
use App\Service\AppSettings;
use App\Tests\DoctrineIntegrationTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A repair order is like paper: the rates and what each service and line is taxed by are the ones it
 * started with. A later change to Settings > Tax Rates, to a Tax Class, or to a product's sales tax code
 * never moves an existing repair order's totals; only what is added afterwards takes the new class.
 */
final class RepairOrderKeepsItsTaxesTest extends DoctrineIntegrationTestCase
{
    private RepairOrderWriter $writer;
    private TaxRate $gst;
    private TaxRate $pst;
    private TaxClass $both;
    private TaxClass $gstOnly;
    private TaxClass $exempt;
    private Client $client;
    private Vehicle $vehicle;
    private ServiceItem $service;
    private Labour $labour;
    private ProductCore $part;

    protected function setUp(): void
    {
        parent::setUp();

        $staff = (new AdminUser())->setEmail('admin@example.invalid')->setPassword('x')->setRoles([StaffRole::Admin->value])->setFirstName('Ann')->setLastName('Admin');
        $this->gst = new TaxRate(TaxRate::GST, 'GST', 5);
        $this->pst = new TaxRate(TaxRate::PST, 'PST', 7);
        $this->both = (new TaxClass())->setCode('S')->setName('GST + PST')->setRates([$this->gst, $this->pst]);
        $this->gstOnly = (new TaxClass())->setCode('G')->setName('GST only')->setRates([$this->gst]);
        $this->exempt = (new TaxClass())->setCode('E')->setName('Exempt');
        $this->client = (new Client())->setFirstName('Dan')->setLastName('Kovac');
        $this->vehicle = (new Vehicle($this->client))->setYear(2016)->setManufacturer('Honda')->setModel('Civic')->setMileage('100000');
        $this->service = (new ServiceItem())->setName('Brake job')->setPrice('100.00')->setTaxClass($this->both);
        $this->labour = (new Labour())->setCode('LAB')->setName('Shop labour')->setPrice('40.00')->setTaxClass($this->both);
        $this->part = (new ProductCore())->setSku('PAD-1')->setName('Brake pads')->setCostPrice('10.000000')->setDefaultPrice('20.000000')->setSalesTaxCode('S');
        array_map($this->em->persist(...), [$staff, $this->gst, $this->pst, $this->both, $this->gstOnly, $this->exempt, $this->client, $this->vehicle, $this->service, $this->labour, $this->part]);
        $this->em->flush();
        self::getContainer()->get(AppSettings::class)->clearCache();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($staff, 'admin', $staff->getRoles()));

        $this->writer = self::getContainer()->get(RepairOrderWriter::class);
    }

    public function testChangingAServicesTaxClassLeavesAnExistingRepairOrderAlone(): void
    {
        $repairOrder = $this->newRepairOrder();
        $totals = $this->totals($repairOrder);

        $this->service->setTaxClass($this->gstOnly);
        $this->em->flush();
        $this->save($repairOrder);

        self::assertSame($totals, $this->totals($repairOrder), 'a re-save after the catalogue changed moves nothing');

        $this->save($repairOrder, [$this->serviceRow()]);
        $jobs = $repairOrder->getJobs();
        self::assertTrue($jobs[0]->getTax()->pst, 'the service already on the order keeps its PST');
        self::assertFalse($jobs[1]->getTax()->pst, 'a service added now takes the catalogue\'s class: PST exempt');
        self::assertTrue($jobs[1]->getTax()->gst);
    }

    public function testChangingALabourTaxClassLeavesAnExistingLineAlone(): void
    {
        $repairOrder = $this->newRepairOrder();
        $totals = $this->totals($repairOrder);

        $this->labour->setTaxClass($this->exempt);
        $this->em->flush();
        $this->save($repairOrder);

        self::assertSame($totals, $this->totals($repairOrder));

        $this->save($repairOrder, [], [$this->labourRow()]);
        $lines = $repairOrder->getJobs()[0]->getLines();
        self::assertTrue($lines[0]->getTax()->gst && $lines[0]->getTax()->pst, 'the old labour line keeps both taxes');
        self::assertFalse($lines[2]->getTax()->gst || $lines[2]->getTax()->pst, 'a labour line added now is exempt');
    }

    public function testChangingAProductsTaxCodeLeavesAnExistingPartLineAlone(): void
    {
        $repairOrder = $this->newRepairOrder();
        $totals = $this->totals($repairOrder);

        $this->part->setSalesTaxCode('G');
        $this->em->flush();
        $this->save($repairOrder);

        self::assertSame($totals, $this->totals($repairOrder));

        $this->save($repairOrder, [], [$this->partRow()]);
        $lines = $repairOrder->getJobs()[0]->getLines();
        self::assertTrue($lines[1]->getTax()->pst, 'the old part line keeps PST');
        self::assertFalse($lines[2]->getTax()->pst, 'a part line added now takes the product\'s code: GST only');
    }

    public function testChangingSettingsRatesLeavesAnExistingRepairOrderAndItsTotalsAlone(): void
    {
        $repairOrder = $this->newRepairOrder();
        $totals = $this->totals($repairOrder);
        self::assertSame([5, 7], [$repairOrder->getGstRate(), $repairOrder->getPstRate()]);

        $this->gst->setRate(6);
        $this->pst->setRate(8);
        $this->em->flush();
        self::getContainer()->get(AppSettings::class)->clearCache();

        $this->save($repairOrder);
        self::assertSame([5, 7], [$repairOrder->getGstRate(), $repairOrder->getPstRate()], 'the rates it started with');
        self::assertSame($totals, $this->totals($repairOrder));

        $new = $this->writer->start(null);
        self::assertSame([6, 8], [$new->getGstRate(), $new->getPstRate()], 'a new repair order takes the current rates');
    }

    public function testTheInvoiceMadeFromARepairOrderCarriesItsFrozenTaxes(): void
    {
        $repairOrder = $this->newRepairOrder();
        $this->service->setTaxClass($this->exempt);
        $this->labour->setTaxClass($this->exempt);
        $this->part->setSalesTaxCode('E');
        $this->em->flush();

        $invoice = self::getContainer()->get(RepairOrderInvoicing::class)->issue($repairOrder);

        $taxes = array_map(static fn ($line): array => [$line->chargesGst(), $line->chargesPst()], $invoice->getServiceLines()->toArray());
        self::assertSame([[true, true], [true, true], [true, true]], $taxes, 'service, labour and part: as the repair order froze them');
        self::assertSame([5, 7], [$invoice->getGstRate(), $invoice->getPstRate()]);
    }

    /** @return array{0: string, 1: string, 2: string, 3: string, 4: string} */
    private function totals(RepairOrder $repairOrder): array
    {
        return [$repairOrder->getSubtotal(), $repairOrder->getChargeTotal(), $repairOrder->getGst(), $repairOrder->getPst(), $repairOrder->getTotal()];
    }

    private function serviceRow(): array
    {
        return ['service_id' => (string) $this->service->getId(), 'name' => 'Brake job', 'price' => '100.00', 'quantity' => '1', 'lines' => []];
    }

    private function labourRow(): array
    {
        return ['type' => 'labour', 'item_id' => (string) $this->labour->getId(), 'quantity' => '1', 'unit_price' => '40.00', 'charge_through' => '1'];
    }

    private function partRow(): array
    {
        return ['type' => 'part', 'item_id' => (string) $this->part->getId(), 'quantity' => '1', 'unit_price' => '20.00', 'charge_through' => '1'];
    }

    /** A saved repair order: one service with a charge-through labour line and a charge-through part line, taxed GST 5 + PST 7. */
    private function newRepairOrder(): RepairOrder
    {
        $repairOrder = new RepairOrder(5, 7);
        $errors = $this->writer->save($repairOrder, $this->form($repairOrder, [
            ['id' => '', ...$this->serviceRow(), 'lines' => [$this->labourRow(), $this->partRow()]],
        ]));
        self::assertSame([], $errors);
        self::assertSame(['160.00', '8.00'], [$repairOrder->getSubtotal(), $repairOrder->getGst()]);
        self::assertNotSame('0.00', $repairOrder->getPst());

        return $repairOrder;
    }

    /**
     * Saves $repairOrder again as the page would post it: what it has, plus $extraJobs and $extraLines
     * (added to its first service).
     *
     * @param list<array<string, mixed>> $extraJobs
     * @param list<array<string, mixed>> $extraLines
     */
    private function save(RepairOrder $repairOrder, array $extraJobs = [], array $extraLines = []): void
    {
        $posted = [];
        foreach ($repairOrder->getJobs() as $n => $job) {
            $lines = array_map(static fn ($line): array => [
                'id' => (string) $line->getId(), 'type' => $line->getType()->value, 'item_id' => (string) $line->getItemId(),
                'quantity' => $line->getQuantity(), 'unit_price' => $line->getUnitPrice(), 'charge_through' => $line->isChargeThrough() ? '1' : '0',
            ], $job->getLines());
            $posted[] = [
                'id' => (string) $job->getId(), 'service_id' => (string) $job->getService()?->getId(), 'name' => $job->getName(),
                'price' => $job->getPrice(), 'quantity' => $job->getQuantity(), 'lines' => $n === 0 ? [...$lines, ...$extraLines] : $lines,
            ];
        }
        $errors = $this->writer->save($repairOrder, $this->form($repairOrder, [...$posted, ...$extraJobs]));
        self::assertSame([], $errors);
        $this->em->flush();
    }

    /** @param list<array<string, mixed>> $jobs */
    private function form(RepairOrder $repairOrder, array $jobs): RepairOrderForm
    {
        return RepairOrderForm::fromRequest(new Request(request: [
            'status' => 'estimate_being_built',
            'client_id' => (string) $this->client->getId(),
            'vehicle_id' => (string) $this->vehicle->getId(),
            'gst_rate' => (string) $repairOrder->getGstRate(),
            'pst_rate' => (string) $repairOrder->getPstRate(),
            'jobs' => $jobs,
        ]));
    }
}
