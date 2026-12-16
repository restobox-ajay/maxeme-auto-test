<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Concurrency;

use App\Entity\AdminUser;
use App\Maxeme\Accounting\RepairOrderCalculator;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\DeclinedWork;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\Reminder;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\RepairOrderJob;
use App\Maxeme\Entity\ServiceCategory;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Enum\CategoryStatus;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Tests\DoctrineIntegrationTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Shared setup for the concurrency tests (#798 #800 #802 #804 #828 #838 #894): two actions on the same record, the
 * second made from a page that read it BEFORE the first committed -> exactly one wins, the other is refused
 * (409 / an error) and nothing it would have written is stored.
 *
 * The interleaving is deterministic, not timing-based: the kernel keeps ONE entity manager across the requests of a
 * test (disableReboot), so it holds the record as the "slow" request read it; "the other request" commits through a
 * SECOND, separate SQLite connection (a real second writer on the same file); then the slow request is sent with the
 * version it read. Without the lock (read -> check -> write on the stale copy) the slow request succeeds and
 * overwrites / duplicates; with it, its claim `UPDATE ... SET version = version + 1 WHERE id = ? AND version = ?`
 * changes no row and it is refused.
 */
abstract class ConcurrencyTestCase extends DoctrineIntegrationTestCase
{
    protected KernelBrowser $browser;
    protected Connection $other;
    protected string $token = '';

    protected function setUp(): void
    {
        parent::setUp();

        $admin = (new AdminUser())->setEmail('boss@maxeme.test')->setUsername('boss')->setPassword('x')->setRoles(['ROLE_SUPER_ADMIN'])->setFirstName('Boss')->setLastName('Owner');
        $this->em->persist($admin);
        $this->em->flush();

        $this->browser = self::getContainer()->get('test.client');
        $this->browser->disableReboot();
        $this->browser->setServerParameter('HTTP_HOST', 'admin.localhost');
        $this->browser->loginUser($admin, 'admin');
        $this->browser->request('GET', '/admin/repair-orders/new');
        self::assertSame(200, $this->browser->getResponse()->getStatusCode());
        preg_match('/csrf-token" content="([^"]+)"/', (string) $this->browser->getResponse()->getContent(), $found);
        $this->token = $found[1] ?? '';
        self::assertNotSame('', $this->token);

        /** @var string $path */
        $path = $this->em->getConnection()->getParams()['path'];
        $this->other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $this->other->executeStatement('PRAGMA busy_timeout = 500');
    }

    protected function tearDown(): void
    {
        $this->other->close();
        parent::tearDown();
    }

    /**
     * Runs $competitor (another request committing through the second connection) right after the NEXT
     * request loads an entity of $class: its read is then stale before it decides or writes anything.
     * The kernel resets the entity manager between requests, so this is the only way to interleave.
     *
     * @param class-string $class
     */
    protected function afterNextLoadOf(string $class, \Closure $competitor): void
    {
        $manager = $this->em->getEventManager();
        $manager->addEventListener(\Doctrine\ORM\Events::postLoad, new class ($manager, $class, $competitor) {
            private bool $fired = false;

            public function __construct(private readonly \Doctrine\Common\EventManager $manager, private readonly string $class, private readonly \Closure $competitor)
            {
            }

            public function postLoad(\Doctrine\ORM\Event\PostLoadEventArgs $args): void
            {
                if ($this->fired || !$args->getObject() instanceof $this->class) {
                    return;
                }
                $this->fired = true;
                $this->manager->removeEventListener(\Doctrine\ORM\Events::postLoad, $this);
                ($this->competitor)();
            }
        });
    }

    /** @param array<string, mixed> $params */
    protected function post(string $path, array $params): void
    {
        $this->browser->request('POST', $path, $params + ['_token' => $this->token]);
    }

    protected function flashes(string $type): string
    {
        return implode(' ', $this->browser->getRequest()->getSession()->getFlashBag()->peek($type));
    }

    protected function versionOf(RepairOrder $ro): int
    {
        return $this->versionOfRow('maxeme_repair_order', $ro->getId());
    }

    protected function versionOfRow(string $table, ?int $id): int
    {
        return (int) $this->other->fetchOne(sprintf('SELECT version FROM %s WHERE id = ?', $table), [$id]);
    }

    /** @return array<string, mixed> every field of the repair order's edit form as the page renders it */
    protected function editFormPayload(RepairOrder $ro): array
    {
        $crawler = $this->browser->request('GET', sprintf('/admin/repair-orders/%d/edit', $ro->getId()));
        self::assertSame(200, $this->browser->getResponse()->getStatusCode());

        return $crawler->filter('#repair-order-form')->form()->getPhpValues();
    }

    protected function repairOrder(RepairOrderStatus $status, ?Vehicle $vehicle = null): RepairOrder
    {
        if ($vehicle === null) {
            $client = (new Client())->setFirstName('Dan')->setLastName('Kovac' . random_int(1, 9999));
            $vehicle = (new Vehicle($client))->setYear(2016)->setManufacturer('Honda')->setModel('Civic')->setMileage('100000');
            $this->em->persist($client);
            $this->em->persist($vehicle);
        }
        $ro = (new RepairOrder(5, 7))->setCustomer($vehicle->getClient(), $vehicle);
        $ro->setStatus($status);
        $job = (new RepairOrderJob($ro))->setName('Brake job')->setQuantity('1.00')->setPrice('100.00');
        $ro->replaceJobs([$job]);
        self::getContainer()->get(RepairOrderCalculator::class)->apply($ro);
        $this->em->persist($ro);
        $this->em->flush();

        return $ro;
    }

    /** @return array{0: RepairOrder, 1: DeclinedWork} an open repair order and a declined $20.00 service of the same vehicle */
    protected function repairOrderWithDeclinedWork(): array
    {
        $ro = $this->repairOrder(RepairOrderStatus::Authorized);
        $old = $this->repairOrder(RepairOrderStatus::Cancelled, $ro->getVehicle());
        $declined = DeclinedWork::ofJob((new RepairOrderJob($old))->setName('Wipers')->setQuantity('1.00')->setPrice('20.00'), $old, 'Too dear');
        $this->em->persist($declined);
        $this->em->flush();

        return [$ro, $declined];
    }

    protected function reminder(): Reminder
    {
        $client = (new Client())->setFirstName('Ann')->setLastName('Lee');
        $vehicle = (new Vehicle($client))->setYear(2018)->setManufacturer('Mazda')->setModel('3');
        $reminder = new Reminder($client, $vehicle, null, 'Oil change due', new \DateTimeImmutable('2026-12-20'));
        array_map($this->em->persist(...), [$client, $vehicle, $reminder]);
        $this->em->flush();

        return $reminder;
    }
}
