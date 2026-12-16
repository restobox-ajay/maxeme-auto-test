<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Concurrency (#798 #800 #802 #804 #828 #838 #894): an optimistic-lock `version` on the records two
 * people can act on at once (repair order, declined work, reminder, service category). Every action
 * carries the version it read; the claim in App\Maxeme\Concurrency\VersionGuard refuses it when the
 * stored one has moved on. Existing rows start at 1.
 */
final class Version20261216100000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    private const TABLES = ['maxeme_repair_order', 'maxeme_declined_work', 'maxeme_reminder', 'maxeme_service_category'];

    public function getDescription(): string
    {
        return 'Maxeme: version column on repair orders, declined work, reminders and service categories (optimistic lock)';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            if (!$this->columnExists($table, 'version')) {
                $this->addSql(sprintf('ALTER TABLE %s ADD COLUMN version INTEGER DEFAULT 1 NOT NULL', $table));
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            $this->addSql(sprintf('ALTER TABLE %s DROP COLUMN version', $table));
        }
    }
}
