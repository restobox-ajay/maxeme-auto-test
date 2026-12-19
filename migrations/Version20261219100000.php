<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * MA-045: a repair order's quote is made on purpose (Create Quote) and can be removed while it is not
 * sent or answered. quote_created_at holds when it was made; null = no quote yet. A quote already sent
 * (Pending on Estimate), approved or declined counts as made without it (RepairOrder::hasQuote()).
 */
final class Version20261219100000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    public function getDescription(): string
    {
        return 'Repair order: quote_created_at (the quote is created on purpose)';
    }

    public function up(Schema $schema): void
    {
        if (!$this->columnExists('maxeme_repair_order', 'quote_created_at')) {
            $this->addSql('ALTER TABLE maxeme_repair_order ADD COLUMN quote_created_at DATETIME DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE maxeme_repair_order DROP COLUMN quote_created_at');
    }
}
