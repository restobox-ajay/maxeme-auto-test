<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Entity\AdminUser;
use App\Maxeme\Dto\RepairOrderForm;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Security\StaffRole;
use App\Maxeme\Service\RepairOrderWriter;
use App\Maxeme\Validation\AmountTier;
use App\Maxeme\Validation\RowLimits;
use App\Tests\DoctrineIntegrationTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/** #806 / #808: a repair order save refuses absurd amounts and too many rows, loudly, writing nothing. */
final class RepairOrderWriterLimitsTest extends DoctrineIntegrationTestCase
{
    private RepairOrderWriter $writer;
    private Client $client;
    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = (new AdminUser())->setEmail('super@example.invalid')->setPassword('x')->setRoles([StaffRole::SuperAdmin->value]);
        $this->client = (new Client())->setFirstName('Dan')->setLastName('Kovac');
        $this->vehicle = (new Vehicle($this->client))->setYear(2016)->setManufacturer('Honda')->setModel('Civic')->setMileage('100000');
        array_map($this->em->persist(...), [$admin, $this->client, $this->vehicle]);
        $this->em->flush();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'admin', $admin->getRoles()));
        $this->writer = self::getContainer()->get(RepairOrderWriter::class);
    }

    /** @param array<string, mixed> $extra */
    private function post(array $extra): RepairOrderForm
    {
        return RepairOrderForm::fromRequest(Request::create('/admin/repair-orders/new', 'POST', [
            'status' => 'estimate_being_built',
            'client_id' => (string) $this->client->getId(),
            'vehicle_id' => (string) $this->vehicle->getId(),
            'gst_rate' => '5',
            'pst_rate' => '7',
        ] + $extra));
    }

    private function save(RepairOrderForm $form): array
    {
        return $this->writer->save($this->writer->start(null), $form);
    }

    public function testAServiceAtTheTicketsAbsurdPriceAndQuantityIsRefusedAndNothingIsSaved(): void
    {
        $errors = $this->save($this->post(['jobs' => [['name' => 'Big', 'price' => '99999.99', 'quantity' => '99999.99']]]));

        self::assertNotSame([], $errors);
        self::assertContains('Service 1: ' . AmountTier::Quantity->message(), $errors);
        self::assertSame(0, $this->em->getRepository(RepairOrder::class)->count([]));
    }

    public function testAHugeFeeIsRefused(): void
    {
        $errors = $this->save($this->post(['charges' => [['kind' => 'fee', 'label' => 'Fee', 'amount' => '99999999.99']]]));

        self::assertContains('Fee / discount 1: ' . AmountTier::Fee->message(), $errors);
    }

    public function testALineThatComesToMoreThanALineMayIsRefused(): void
    {
        // 9,999.99 x 99,999.99 is each inside its own tier but comes to about 1e9.
        $errors = $this->save($this->post(['jobs' => [['name' => 'Big', 'price' => '99999.99', 'quantity' => '9999.99']]]));

        self::assertContains('Service 1: ' . AmountTier::LineTotal->message(), $errors);
    }

    public function testADocumentTotalOverTheColumnIsRefused(): void
    {
        // 20 services of 9,999,999 each: every line fits, the document does not fit DECIMAL(10,2).
        $jobs = array_fill(0, 11, ['name' => 'Engine', 'price' => '99999.99', 'quantity' => '99.99']);
        $errors = $this->save($this->post(['jobs' => $jobs]));

        self::assertContains(AmountTier::DocumentTotal->message(), $errors);
        self::assertSame(0, $this->em->getRepository(RepairOrder::class)->count([]));
    }

    public function testMoreServicesThanTheCapFailsLoudlyNotPartially(): void
    {
        $jobs = [];
        for ($i = 0; $i < RowLimits::SERVICES + 1; ++$i) {
            $jobs[] = ['name' => 'Service ' . $i, 'price' => '1.00', 'quantity' => '1'];
        }
        $errors = $this->save($this->post(['jobs' => $jobs]));

        self::assertArrayHasKey('rows', $errors);
        self::assertStringContainsString('at most 60 services', $errors['rows']);
        self::assertSame(0, $this->em->getRepository(RepairOrder::class)->count([]), 'nothing saved, not even the first 60');
    }

    public function testMoreLinesThanTheCapOnOneServiceIsRefused(): void
    {
        $lines = array_fill(0, RowLimits::LINES_PER_SERVICE + 1, ['type' => 'discount', 'unit_price' => '1.00']);
        $errors = $this->save($this->post(['jobs' => [['name' => 'One', 'price' => '1.00', 'quantity' => '1', 'lines' => $lines]]]));

        self::assertStringContainsString('lines on service 1', $errors['rows'] ?? '');
    }

    public function testTruncatedFormIsReportedAsTruncationNotAsMissingGstRates(): void
    {
        $form = RepairOrderForm::fromRequest(Request::create('/admin/repair-orders/new', 'POST', [
            // 1,000 fields reached the app (max_input_vars) and the rates, posted last, never did.
            'jobs' => array_fill(0, 50, ['name' => 'S', 'price' => '1.00', 'quantity' => '1', 'a' => '1', 'b' => '2', 'c' => '3', 'd' => '4', 'e' => '5', 'f' => '6', 'g' => '7', 'h' => '8', 'i' => '9', 'j' => '1', 'k' => '2', 'l' => '3', 'm' => '4', 'n' => '5', 'o' => '6', 'p' => '7', 'q' => '8', 'r' => '9']),
            'status' => 'estimate_being_built',
            'client_id' => (string) $this->client->getId(),
            'vehicle_id' => (string) $this->vehicle->getId(),
        ]));
        $errors = $this->save($form);

        self::assertArrayHasKey('rows', $errors);
        self::assertArrayNotHasKey('gstRate', $errors, 'no false "enter the GST rate" error');
        self::assertStringContainsString('Nothing was saved', $errors['rows']);
    }
}
