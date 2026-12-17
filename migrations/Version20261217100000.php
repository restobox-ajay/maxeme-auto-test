<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** MA-036/038: the repair order's "Concern" (printed on the work order). MA-037: work started by a check-in before the quote was approved. */
final class Version20261217100000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    public function getDescription(): string
    {
        return 'Repair order: customer concern, and started before the quote was approved';
    }

    public function up(Schema $schema): void
    {
        if (!$this->columnExists('maxeme_repair_order', 'customer_concern')) {
            $this->addSql('ALTER TABLE maxeme_repair_order ADD COLUMN customer_concern CLOB DEFAULT NULL');
        }
        if (!$this->columnExists('maxeme_repair_order', 'started_unapproved')) {
            $this->addSql('ALTER TABLE maxeme_repair_order ADD COLUMN started_unapproved BOOLEAN DEFAULT 0 NOT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE maxeme_repair_order DROP COLUMN started_unapproved');
        $this->addSql('ALTER TABLE maxeme_repair_order DROP COLUMN customer_concern');
    }
}
