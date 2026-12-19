<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Concurrency;

use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Legacy\Importer\VehicleImporter;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * #607 owner decision: a vehicle is keyed by its own id, never by its VIN. Two vehicles can share a VIN
 * (the car sold to a new owner who comes to the shop too): no save, reactivation or import is refused,
 * and no vehicle is made inactive for it. At most a notice is shown.
 */
final class SharedVinNeverBlocksTest extends ConcurrencyTestCase
{
    private const VIN = '1HGCM82633A004352';

    private function vehicle(string $last, bool $active = true): Vehicle
    {
        $client = (new Client())->setFirstName('Pat')->setLastName($last);
        $vehicle = (new Vehicle($client))->setYear(2003)->setManufacturer('Honda')->setModel('Accord')->setVin(self::VIN);
        $this->em->persist($client);
        $this->em->persist($vehicle);
        $this->em->flush();
        if (!$active) {
            $this->other->executeStatement('UPDATE maxeme_vehicle SET active = 0 WHERE id = ?', [$vehicle->getId()]);
        }

        return $vehicle;
    }

    private function activeWithVin(): int
    {
        return (int) $this->other->fetchOne('SELECT COUNT(*) FROM maxeme_vehicle WHERE vin = ? AND active = 1', [self::VIN]);
    }

    public function testVinIsNeverTheKey(): void
    {
        $meta = $this->em->getClassMetadata(Vehicle::class);
        self::assertSame(['id'], $meta->getIdentifierFieldNames());
        self::assertFalse($meta->isUniqueField('vin'));
        $indexes = $this->other->createSchemaManager()->listTableIndexes('maxeme_vehicle');
        foreach ($indexes as $index) {
            self::assertFalse($index->isUnique() && in_array('vin', array_map('strtolower', $index->getColumns()), true), $index->getName() . ' makes the VIN unique');
        }
    }

    public function testANewOwnersCarWithTheSameVinIsSaved(): void
    {
        $this->vehicle('Seller');
        $buyer = (new Client())->setFirstName('Pat')->setLastName('Buyer');
        $this->em->persist($buyer);
        $this->em->flush();

        $this->post(sprintf('/admin/clients/%d/vehicles', $buyer->getId()), ['manufacturer' => 'Honda', 'model' => 'Accord', 'year' => '2003', 'vin' => strtolower(self::VIN)]);

        self::assertSame('', $this->flashes('error'));
        self::assertSame(2, $this->activeWithVin(), 'both owners keep an active vehicle');
        self::assertStringContainsString('also on', $this->flashes('warning'));
    }

    public function testEditingToASharedVinIsSaved(): void
    {
        $this->vehicle('Seller');
        $mine = $this->vehicle('Buyer');
        $this->other->executeStatement('UPDATE maxeme_vehicle SET vin = NULL WHERE id = ?', [$mine->getId()]);
        $this->em->clear();

        $this->post(sprintf('/admin/vehicles/%d', $mine->getId()), ['manufacturer' => 'Honda', 'model' => 'Accord', 'year' => '2003', 'vin' => self::VIN]);

        self::assertSame('', $this->flashes('error'));
        self::assertSame(self::VIN, $this->other->fetchOne('SELECT vin FROM maxeme_vehicle WHERE id = ?', [$mine->getId()]));
    }

    public function testReactivatingACarWhoseVinIsOnAnotherActiveCarWorks(): void
    {
        $this->vehicle('Buyer');
        $old = $this->vehicle('Seller', false);
        $this->em->clear();

        $this->post(sprintf('/admin/vehicles/%d/reactivate', $old->getId()), []);

        self::assertSame('', $this->flashes('error'));
        self::assertSame(2, $this->activeWithVin());
    }

    public function testImportKeepsEveryVehicleWithASharedVinActive(): void
    {
        $seller = (new Client())->setFirstName('Pat')->setLastName('Seller');
        $buyer = (new Client())->setFirstName('Pat')->setLastName('Buyer');
        $this->em->persist($seller);
        $this->em->persist($buyer);
        $this->em->flush();

        $legacy = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $legacy->executeStatement('CREATE TABLE vehicles (id INTEGER PRIMARY KEY, owner_id INTEGER, manufacturer TEXT, model TEXT, year INTEGER, vin TEXT, license_plate TEXT, mileage TEXT, color TEXT, note TEXT, active TEXT, last_updated TEXT)');
        foreach ([[901, $seller->getId()], [902, $buyer->getId()]] as [$id, $owner]) {
            $legacy->insert('vehicles', ['id' => $id, 'owner_id' => $owner, 'manufacturer' => 'Honda', 'model' => 'Accord', 'year' => 2003, 'vin' => self::VIN, 'license_plate' => 'ABC' . $id, 'mileage' => '100000', 'color' => null, 'note' => null, 'active' => '1', 'last_updated' => '2020-01-01 00:00:00']);
        }

        /** @var VehicleImporter $importer */
        $importer = self::getContainer()->get(VehicleImporter::class);
        $importer->import($legacy, new SymfonyStyle(new ArrayInput([]), new NullOutput()));

        self::assertSame(2, $this->activeWithVin(), 'the import made a vehicle inactive for sharing a VIN');
    }
}
