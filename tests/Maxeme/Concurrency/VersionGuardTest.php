<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Concurrency;

use App\Maxeme\Concurrency\StaleVersionException;
use App\Maxeme\Concurrency\VersionGuard;
use App\Maxeme\Entity\ServiceCategory;
use App\Maxeme\Enum\CategoryStatus;
use App\Tests\DoctrineIntegrationTestCase;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;

/** The one lock behind #798 #800 #802 #804 #828 #838 #894. */
final class VersionGuardTest extends DoctrineIntegrationTestCase
{
    private VersionGuard $guard;
    private ServiceCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->guard = self::getContainer()->get(VersionGuard::class);
        $this->category = (new ServiceCategory())->setName('Brakes');
        $this->em->persist($this->category);
        $this->em->flush();
    }

    #[DataProvider('unusable')]
    public function testAMissingBlankOrNonNumericVersionIsRefused(mixed $raw): void
    {
        $this->expectException(StaleVersionException::class);
        VersionGuard::expected($raw);
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function unusable(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'spaces' => ['  '];
        yield 'text' => ['abc'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-3'];
        yield 'decimal' => ['1.5'];
        yield 'array' => [['1']];
    }

    public function testAWholeNumberIsAccepted(): void
    {
        self::assertSame(7, VersionGuard::expected(' 7 '));
        self::assertSame(3, VersionGuard::expected(3));
    }

    public function testASecondWriterThatCommittedFirstMakesTheClaimFailAndTheWorkNeverRuns(): void
    {
        $read = $this->category->getVersion();
        // Another connection (another request) commits a change after this one read the row.
        $this->other()->executeStatement("UPDATE maxeme_service_category SET name = 'Theirs', version = version + 1 WHERE id = ?", [$this->category->getId()]);

        $ran = false;
        try {
            $this->guard->run([[$this->category, $read]], function () use (&$ran): void { $ran = true; });
            self::fail('a stale claim must be refused');
        } catch (StaleVersionException $exception) {
            self::assertStringContainsString('submit again', $exception->getMessage());
        }

        self::assertFalse($ran);
        self::assertSame('Theirs', $this->other()->fetchOne('SELECT name FROM maxeme_service_category WHERE id = ?', [$this->category->getId()]));
    }

    public function testTheWinnerBumpsTheVersionAndTheSameVersionCannotBeClaimedAgain(): void
    {
        $read = $this->category->getVersion();
        $this->guard->run([[$this->category, $read]], fn () => $this->category->setStatus(CategoryStatus::Hidden));

        self::assertSame('Hidden', $this->other()->fetchOne('SELECT status FROM maxeme_service_category WHERE id = ?', [$this->category->getId()]));
        self::assertGreaterThan($read, (int) $this->other()->fetchOne('SELECT version FROM maxeme_service_category WHERE id = ?', [$this->category->getId()]));

        $this->expectException(StaleVersionException::class);
        $this->guard->run([[$this->category, $read]], fn () => $this->category->setStatus(CategoryStatus::Visible));
    }

    public function testAnExceptionInTheWorkRollsTheClaimBack(): void
    {
        $read = $this->category->getVersion();
        try {
            $this->guard->run([[$this->category, $read]], static function (): void { throw new \DomainException('no'); });
        } catch (\DomainException) {
        }

        self::assertSame($read, (int) $this->other()->fetchOne('SELECT version FROM maxeme_service_category WHERE id = ?', [$this->category->getId()]), 'a failed action does not use up the page\'s version');
    }

    public function testAWorkResultThatSaysNoRollsBackToo(): void
    {
        $read = $this->category->getVersion();
        $result = $this->guard->run([[$this->category, $read]], fn (): array => ['name' => 'invalid'], static fn (array $errors): bool => $errors === []);

        self::assertSame(['name' => 'invalid'], $result);
        self::assertSame($read, (int) $this->other()->fetchOne('SELECT version FROM maxeme_service_category WHERE id = ?', [$this->category->getId()]));
    }

    private function other(): \Doctrine\DBAL\Connection
    {
        /** @var string $path */
        $path = $this->em->getConnection()->getParams()['path'];
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $connection->executeStatement('PRAGMA busy_timeout = 2000');

        return $connection;
    }
}
