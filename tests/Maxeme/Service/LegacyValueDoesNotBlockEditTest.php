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
        self::assertEqualsCanonicalizing(['licensePlate', 'vin', 'mileage', 'year'], array_keys($kept));
    }

    public function testAChangedValueIsStillValidated(): void
    {
        $vehicle = $this->oldVehicle();
        $data = VehicleData::fromEntity($vehicle);
        $data->licensePlate = 'NOT A PLATE!!';

        $errors = $this->records->validateEdit($data, $vehicle, $kept);
        self::assertArrayHasKey('licensePlate', $errors);
        self::assertArrayNotHasKey('vin', $errors);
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
