<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * MA-053: a repair order paid in full while it stays Completed (MA-046) is locked (paid_lock), and the
 * repair order page remembers how many service slots it had (job_slots), so a blank slot deleted by
 * hand stays deleted. Repair orders already Completed and paid in full are locked now.
 */
final class Version20261222100000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    public function getDescription(): string
    {
        return 'Repair order: paid_lock (paid in full while Completed) and job_slots (service slots shown)';
    }

    public function up(Schema $schema): void
    {
        if (!$this->columnExists('maxeme_repair_order', 'paid_lock')) {
            $this->addSql('ALTER TABLE maxeme_repair_order ADD COLUMN paid_lock BOOLEAN DEFAULT 0 NOT NULL');
        }
        if (!$this->columnExists('maxeme_repair_order', 'job_slots')) {
            $this->addSql('ALTER TABLE maxeme_repair_order ADD COLUMN job_slots SMALLINT DEFAULT NULL');
        }
        // Completed (or Picked Up) and paid in full: every live invoice paid, and they add up to its total.
        $this->addSql(<<<'SQL'
            UPDATE maxeme_repair_order SET paid_lock = 1
            WHERE status IN ('completed', 'completed_picked_up')
              AND EXISTS (SELECT 1 FROM maxeme_invoice i WHERE i.repair_order_id = maxeme_repair_order.id AND i.status <> 'cancelled')
              AND NOT EXISTS (SELECT 1 FROM maxeme_invoice i WHERE i.repair_order_id = maxeme_repair_order.id AND i.status NOT IN ('paid', 'cancelled'))
              AND (SELECT ROUND(SUM(i.total_price) * 100) FROM maxeme_invoice i WHERE i.repair_order_id = maxeme_repair_order.id AND i.status <> 'cancelled') >= ROUND(maxeme_repair_order.total * 100)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE maxeme_repair_order DROP COLUMN job_slots');
        $this->addSql('ALTER TABLE maxeme_repair_order DROP COLUMN paid_lock');
    }
}
