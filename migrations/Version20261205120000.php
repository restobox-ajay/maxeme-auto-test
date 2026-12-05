<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QA #25: each repair order service remembers its approval (approved_at / approved_via), so a change
 * order keeps the first approval and the quote tells approved work from work added since. Services of
 * repair orders already approved take that approval (which of them were added later is not known).
 */
final class Version20261205120000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    public function getDescription(): string
    {
        return 'Maxeme: maxeme_repair_order_job.approved_at / approved_via (per-service approval)';
    }

    public function up(Schema $schema): void
    {
        if (!$this->columnExists('maxeme_repair_order_job', 'approved_at')) {
            $this->addSql('ALTER TABLE maxeme_repair_order_job ADD COLUMN approved_at DATETIME DEFAULT NULL');
        }
        if (!$this->columnExists('maxeme_repair_order_job', 'approved_via')) {
            $this->addSql('ALTER TABLE maxeme_repair_order_job ADD COLUMN approved_via VARCHAR(20) DEFAULT NULL');
        }
        $this->addSql('UPDATE maxeme_repair_order_job SET approved_at = (SELECT r.quote_approved_at FROM maxeme_repair_order r WHERE r.id = maxeme_repair_order_job.repair_order_id), approved_via = (SELECT r.quote_approved_via FROM maxeme_repair_order r WHERE r.id = maxeme_repair_order_job.repair_order_id) WHERE approved_at IS NULL AND repair_order_id IN (SELECT id FROM maxeme_repair_order WHERE quote_approved_at IS NOT NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE maxeme_repair_order_job DROP COLUMN approved_via');
        $this->addSql('ALTER TABLE maxeme_repair_order_job DROP COLUMN approved_at');
    }
}
