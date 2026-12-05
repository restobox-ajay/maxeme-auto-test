<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QA #16: a repair order service has a quantity (tires x4); its price is per unit. Existing ones are 1.
 */
final class Version20261205100000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    public function getDescription(): string
    {
        return 'Maxeme: maxeme_repair_order_job.quantity (default 1)';
    }

    public function up(Schema $schema): void
    {
        if (!$this->columnExists('maxeme_repair_order_job', 'quantity')) {
            $this->addSql("ALTER TABLE maxeme_repair_order_job ADD COLUMN quantity NUMERIC(10, 2) DEFAULT '1.00' NOT NULL");
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE maxeme_repair_order_job DROP COLUMN quantity');
    }
}
