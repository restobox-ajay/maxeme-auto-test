<?php

declare(strict_types=1);

namespace App\Tests\Validation;

use App\Maxeme\Dto\AppointmentData;
use App\Maxeme\Dto\IssuedInvoiceForm;
use App\Maxeme\Dto\ReminderRequest;
use App\Maxeme\Dto\RepairOrderAppointmentData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

/** The DTO half of the date guard: what the gate does not catch (9999 passes the loose bound) still fails here. */
final class DateRangeOnDtosTest extends TestCase
{
    /** @return list<string> the property paths that failed */
    private function failing(object $dto): array
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $paths = [];
        foreach ($validator->validate($dto) as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }

    /** @return iterable<string, array{string, bool}> */
    public static function dates(): iterable
    {
        yield 'next week' => [(new \DateTimeImmutable('+7 days'))->format('Y-m-d\TH:i'), true];
        yield 'a 2019 backdated invoice' => ['2019-06-01T10:00', true];
        yield 'issued invoice 9999-12-31T23:59 (#818)' => ['9999-12-31T23:59', false];
        yield 'year 10000' => ['10000-01-01T00:00', false];
        yield 'before 2000' => ['1999-12-31T23:59', false];
    }

    #[DataProvider('dates')]
    public function testIssuedInvoiceDate(string $date, bool $ok): void
    {
        $form = new IssuedInvoiceForm();
        $form->status = 'Issued';
        $form->date = $date;
        self::assertSame($ok, !in_array('date', $this->failing($form), true));
    }

    #[DataProvider('dates')]
    public function testRepairOrderAppointmentStartAndPromised(string $date, bool $ok): void
    {
        $row = new RepairOrderAppointmentData();
        $row->start = $date;
        $row->promised = $date;
        $failed = $this->failing($row);
        self::assertSame($ok, !in_array('start', $failed, true));
        self::assertSame($ok, !in_array('promised', $failed, true));
    }

    public function testReminderDate(): void
    {
        foreach (['0001-01-01' => false, '1969-12-31' => false, '9999-12-31' => false, (new \DateTimeImmutable('+2 months'))->format('Y-m-d') => true] as $date => $ok) {
            $dto = new ReminderRequest();
            $dto->vehicleId = 1;
            $dto->reminderDate = (string) $date;
            self::assertSame($ok, !in_array('reminderDate', $this->failing($dto), true), (string) $date);
        }
    }

    public function testAppointmentFormStartAndEnd(): void
    {
        $data = new AppointmentData();
        $data->type = 'other';
        $data->start = '1999-12-31 10:00:00';
        $data->end = '9999-12-31 10:00:00';
        $failed = $this->failing($data);
        self::assertContains('start', $failed);
        self::assertContains('end', $failed);
    }
}
