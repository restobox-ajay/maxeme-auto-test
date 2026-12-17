<?php

declare(strict_types=1);

namespace App\Maxeme\Concurrency;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * ONE lock for every "read it, decide, change it" action on a contested record (issue-invoice, quote
 * approve / decline, RO edit with its edit_token, declined-work add-back, reminder status, category
 * toggle): the version the request read must still be the version stored, or nothing happens.
 *
 * Every guarded entity carries an `#[ORM\Version]` column. {@see self::run()}:
 *
 *  1. opens a transaction whose FIRST statement is the claim, an
 *     `UPDATE <table> SET version = version + 1 WHERE id = ? AND version = ?` per entity. A write as
 *     the very first statement is what takes SQLite's write lock up front (the repo's idiom, see
 *     OrderController::edit(): a deferred BEGIN takes no lock until the first write, and the claim is
 *     that write), so a competing request WAITS here (busy_timeout) rather than interleaving. Once it
 *     gets the lock the version it compares against is the committed one;
 *  2. 0 rows changed = someone committed since the request read it: refused with
 *     {@see StaleVersionException} (ask the user to submit again). The check, the claim and the bump
 *     are one statement, so there is no window between "read" and "write" for a second request;
 *  3. otherwise it refreshes the claimed entities (what the request loaded may be older than what
 *     the claim saw), runs the work (invoice, decision, status change...), flushes and commits. The
 *     bump committed with the work.
 *
 * A request that carries no version (missing, blank, not a whole number) is refused as well: see
 * {@see self::expected()}. Fail closed, never "no token, no check".
 *
 * After a refused run the entity manager must not be flushed again (its in-memory copy was refreshed
 * to a version that was rolled back): redirect / render and stop.
 */
final class VersionGuard
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * #826: the raw `version` a POST carries, read WITHOUT InputBag::get(), which answers an array
     * (`version[]=1`) with a 400 HTML page. An array comes back as-is so {@see self::expected()}
     * refuses it like any other unusable value (the clean 409), and an absent one as null.
     */
    public static function posted(Request $request, string $field = 'version'): mixed
    {
        return $request->request->all()[$field] ?? null;
    }

    /** The version a request says it read; anything but a positive whole number is refused. */
    public static function expected(mixed $raw, string $what = 'this record'): int
    {
        if (!is_string($raw) && !is_int($raw)) {
            throw StaleVersionException::missing($what);
        }
        $text = trim((string) $raw);
        if ($text === '' || !ctype_digit($text) || (int) $text < 1) {
            throw StaleVersionException::missing($what);
        }

        return (int) $text;
    }

    /**
     * @param list<array{0: object, 1: ?int}> $claims entity and the version the request read; null = take the lock and bump without comparing (a record the request did not read itself)
     * @param \Closure(): mixed $work done after every claim held, inside the same transaction
     * @param \Closure(mixed): bool|null $commitWhen when given and it returns false for the work's result, the transaction is rolled back (version unchanged) and the result returned: for a "validation said no" that is not an error
     *
     * @throws StaleVersionException when a claimed record is no longer at the version the request read
     */
    public function run(array $claims, \Closure $work, ?\Closure $commitWhen = null, string $what = 'This record'): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            foreach ($claims as [$entity, $expected]) {
                $meta = $this->entityManager->getClassMetadata($entity::class);
                $versionColumn = $meta->getColumnName((string) $meta->versionField);
                $idColumn = $meta->getSingleIdentifierColumnName();
                $id = $meta->getIdentifierValues($entity)[$meta->getSingleIdentifierFieldName()] ?? null;
                if ($id === null) {
                    throw new \LogicException('Only a saved record can be claimed.');
                }
                $sql = sprintf('UPDATE %1$s SET %2$s = %2$s + 1 WHERE %3$s = ?', $meta->getTableName(), $versionColumn, $idColumn);
                $params = [$id];
                if ($expected !== null) {
                    $sql .= sprintf(' AND %s = ?', $versionColumn);
                    $params[] = $expected;
                }
                if ($connection->executeStatement($sql, $params) !== 1) {
                    throw StaleVersionException::changed($what);
                }
            }
            foreach ($claims as [$entity]) {
                $this->entityManager->refresh($entity);
            }

            $result = $work();
            if ($commitWhen !== null && !$commitWhen($result)) {
                $connection->rollBack();

                return $result;
            }
            $this->entityManager->flush();
            $connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }
}
