<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QA #42: the repair order's Odometer out, printed on the invoice beside Odometer in.
 */
final class Version20261205090000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    public function getDescription(): string
    {
        return 'Maxeme: maxeme_repair_order.mileage_out (Odometer out)';
    }

    public function up(Schema $schema): void
    {
        if (!$this->columnExists('maxeme_repair_order', 'mileage_out')) {
            $this->addSql('ALTER TABLE maxeme_repair_order ADD COLUMN mileage_out VARCHAR(20) DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE maxeme_repair_order DROP COLUMN mileage_out');
    }
}
