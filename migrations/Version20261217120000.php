<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** #918: a lot saved with a year-0 date ("-0001-11-30") that Doctrine cannot read back made every lot page answer 500. Such dates are cleared. */
final class Version20261217120000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    public function getDescription(): string
    {
        return 'Clear unreadable (before 1900) lot expiry and received dates';
    }

    public function up(Schema $schema): void
    {
        if (!$this->columnExists('inventory_lot', 'expiry')) {
            return;
        }
        $this->addSql("UPDATE inventory_lot SET expiry = NULL WHERE expiry IS NOT NULL AND expiry < '1900-01-01'");
        $this->addSql("UPDATE inventory_lot SET received_at = NULL WHERE received_at IS NOT NULL AND received_at < '1900-01-01'");
    }

    public function down(Schema $schema): void
    {
    }
}
