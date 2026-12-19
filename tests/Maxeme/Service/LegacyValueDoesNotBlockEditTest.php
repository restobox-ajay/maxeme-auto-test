<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Dto\ClientData;
use App\Maxeme\Dto\VehicleData;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Service\RecordWriter;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

/** #607: an old record holding a value the new rules refuse can still be saved when that value is left as stored. */
final class LegacyValueDoesNotBlockEditTest extends TestCase
{
    private RecordWriter $records;

    protected function setUp(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $this->records = new RecordWriter($this->createStub(EntityManagerInterface::class), $validator);
    }

    private function oldVehicle(): Vehicle
    {
        return (new Vehicle(new Client()))->setLicensePlate('N/A')->setVin('IMPORT')->setMileage('84436 MILE')->setYear(216)->setColor('Red');
    }

    public function testUnchangedLegacyValuesDoNotBlockTheSave(): void
    {
        $vehicle = $this->oldVehicle();
        $data = VehicleData::fromEntity($vehicle);
        $data->color = 'Blue'; // the one thing the user changed

        self::assertNotSame([], $this->records->validate($data), 'the stored values are refused by the rules');
        $kept = [];
        self::assertSame([], $this->records->validateEdit($data, $vehicle, $kept));
        self::assertEqualsCanonicalizing(['mileage', 'year'], array_keys($kept), 'VIN and plate are free text: nothing to waive');
    }

    public function testAChangedValueIsStillValidated(): void
    {
        $vehicle = $this->oldVehicle();
        $data = VehicleData::fromEntity($vehicle);
        $data->mileage = 'about a lot';

        $errors = $this->records->validateEdit($data, $vehicle, $kept);
        self::assertArrayHasKey('mileage', $errors);
        self::assertArrayNotHasKey('year', $errors);
    }

    /** Owner decision: the app does not judge what a VIN or a plate is (old cars, Canadian imports). */
    public function testAnyVinOrPlateIsAccepted(): void
    {
        $data = VehicleData::fromEntity($this->oldVehicle());
        $data->year = '2015';
        $data->mileage = '150000';
        foreach (['JZA80-0012345', 'IMPORT', '1HGCM82633AOO4352', 'AB 123 Ö', 'N/A', 'SOLD 2019'] as $text) {
            $data->vin = $text;
            $data->licensePlate = $text;
            self::assertSame([], $this->records->validate($data), $text);
        }
        $data->vin = str_repeat('V', 256);
        self::assertNotSame([], $this->records->validate($data), 'only the column length is enforced');
    }

    public function testClientWithAnOldEmailCanBeEdited(): void
    {
        $client = (new Client())->setFirstName('Ann')->setEmail('name@hotmailcom');
        $data = ClientData::fromEntity($client);
        $data->firstName = 'Anna';

        self::assertNotSame([], $this->records->validate($data));
        self::assertSame([], $this->records->validateEdit($data, $client, $kept));
        self::assertSame(['email'], array_keys($kept));
    }
}
