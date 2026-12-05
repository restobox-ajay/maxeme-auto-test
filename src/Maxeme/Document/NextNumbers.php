<?php

declare(strict_types=1);

namespace App\Maxeme\Document;

use App\Maxeme\Audit\ActivityRecorder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/**
 * Config › Settings › Doc Prefixes › Next number (QA #50 / #36): where each numbering continues, so
 * the shop can start above the old system's numbers (old invoices go up to 20072). A document's
 * number is its record id ("INV-" + 015850), so the next number is the table's next id. Two counters:
 * invoices, and repair orders (their quote and work order share the repair order's number).
 *
 * A new value must be above the highest number already used (no duplicates); the change is recorded
 * in the Activity Log.
 */
final class NextNumbers
{
    private const MAX = 99999999;

    /** key => [table, label, the prefix setting it is shown with] */
    public const SEQUENCES = [
        'invoice' => ['table' => 'maxeme_invoice', 'label' => 'Invoice', 'prefix' => 'invoice_number_prefix'],
        'repair_order' => ['table' => 'maxeme_repair_order', 'label' => 'Repair Order / Quote / Work Order', 'prefix' => MaxemeDocumentPrefixProvider::REPAIR_ORDER],
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly DocumentNumbers $numbers,
        private readonly ActivityRecorder $activity,
    ) {
    }

    /**
     * @return array<string, array{label: string, next: int, highest: int, example: string}>
     */
    public function all(): array
    {
        $rows = [];
        foreach (self::SEQUENCES as $key => $sequence) {
            $next = $this->next($key);
            $rows[$key] = [
                'label' => $sequence['label'],
                'next' => $next,
                'highest' => $this->highest($sequence['table']),
                'example' => $this->numbers->prefix($sequence['prefix']) . str_pad((string) $next, 6, '0', \STR_PAD_LEFT),
            ];
        }

        return $rows;
    }

    /**
     * Saves the next numbers typed in; a blank or unchanged one is left alone.
     *
     * @param array<string, string> $submitted key => number as typed
     *
     * @return ?string the error (nothing saved), or null when saved
     */
    public function save(array $submitted): ?string
    {
        $changes = [];
        foreach (self::SEQUENCES as $key => $sequence) {
            $typed = trim(str_replace(',', '', $submitted[$key] ?? ''));
            if ($typed === '') {
                continue;
            }
            if (preg_match('/^\d+$/', $typed) !== 1 || (int) $typed < 1 || (int) $typed > self::MAX) {
                return sprintf('%s: the next number is a whole number from 1 to %d.', $sequence['label'], self::MAX);
            }
            $next = (int) $typed;
            if ($next === $this->next($key)) {
                continue;
            }
            $highest = $this->highest($sequence['table']);
            if ($next <= $highest) {
                return sprintf('%s: the next number must be higher than %d, the highest number already used (two documents cannot share a number).', $sequence['label'], $highest);
            }
            $changes[$key] = $next;
        }
        if ($changes === []) {
            return null;
        }

        $platform = $this->connection->getDatabasePlatform();
        if (!$platform instanceof SQLitePlatform && !$platform instanceof AbstractMySQLPlatform) {
            return 'Setting the next number is not supported on this database.';
        }

        $before = $after = [];
        foreach ($changes as $key => $next) {
            $label = self::SEQUENCES[$key]['label'];
            $before[$label] = (string) $this->next($key);
            $after[$label] = (string) $next;
            $this->setNext(self::SEQUENCES[$key]['table'], $next);
        }
        $this->activity->settingsChanged('next document numbers', $before, $after);

        return null;
    }

    private function next(string $key): int
    {
        $table = self::SEQUENCES[$key]['table'];
        $platform = $this->connection->getDatabasePlatform();
        $counter = 0;
        if ($platform instanceof SQLitePlatform) {
            $counter = (int) $this->connection->fetchOne('SELECT seq FROM sqlite_sequence WHERE name = ?', [$table]);
        } elseif ($platform instanceof AbstractMySQLPlatform) {
            $counter = (int) $this->connection->fetchOne('SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]) - 1;
        }

        return max($counter, $this->highest($table)) + 1;
    }

    private function highest(string $table): int
    {
        return (int) $this->connection->fetchOne(sprintf('SELECT COALESCE(MAX(id), 0) FROM %s', $table));
    }

    private function setNext(string $table, int $next): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            if ($this->connection->executeStatement('UPDATE sqlite_sequence SET seq = ? WHERE name = ?', [$next - 1, $table]) === 0) {
                $this->connection->executeStatement('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', [$table, $next - 1]);
            }

            return;
        }
        $this->connection->executeStatement(sprintf('ALTER TABLE %s AUTO_INCREMENT = %d', $table, $next));
    }
}
