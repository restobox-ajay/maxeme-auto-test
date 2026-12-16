<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Repository;

use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\DeclinedWork;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\RepairOrderJob;
use App\Maxeme\Repository\DeclinedWorkRepository;
use App\Tests\DoctrineIntegrationTestCase;

/** QA 830: the Declined Work search finds "First Last", not only a first or a last name alone. */
final class DeclinedWorkSearchTest extends DoctrineIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->declined('Dan', 'Kovac', 'Brake pads');
        $this->declined('Dana', 'Smith', 'Oil change');
        $this->em->flush();
    }

    private function declined(string $first, string $last, string $service): void
    {
        $client = (new Client())->setFirstName($first)->setLastName($last);
        $repairOrder = new RepairOrder(5, 7);
        $repairOrder->setCustomer($client, null);
        $job = new RepairOrderJob($repairOrder);
        $job->setName($service);
        foreach ([$client, $repairOrder, $job, DeclinedWork::ofJob($job, $repairOrder)] as $entity) {
            $this->em->persist($entity);
        }
    }

    /** @return list<string> */
    private function names(string $search): array
    {
        return array_map(
            static fn (DeclinedWork $work): string => $work->getName(),
            self::getContainer()->get(DeclinedWorkRepository::class)->followUpList(false, $search),
        );
    }

    public function testFirstAndLastNameTogetherMatch(): void
    {
        self::assertSame(['Brake pads'], $this->names('Dan Kovac'));
        self::assertSame(['Brake pads'], $this->names('kovac  dan'), 'any order, any spacing');
        self::assertSame([], $this->names('Kovac Smith'), 'words from two different customers do not match');
    }

    public function testSingleWordsAndServiceNamesStillMatch(): void
    {
        self::assertSame(['Brake pads'], $this->names('kovac'));
        self::assertSame(['Oil change'], $this->names('oil change'));
        self::assertSame(['Oil change', 'Brake pads'], $this->names('dan'));
    }
}
