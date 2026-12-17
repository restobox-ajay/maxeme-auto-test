<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** #915: a standalone part on an invoice froze no taxes and was always charged GST and PST. Existing rows stay taxed both, which is what every stored total used. */
final class Version20261217130000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    public function getDescription(): string
    {
        return 'Invoice part lines: the taxes each carries, frozen';
    }

    public function up(Schema $schema): void
    {
        foreach (['charges_gst', 'charges_pst'] as $column) {
            if (!$this->columnExists('maxeme_invoice_part', $column)) {
                $this->addSql(sprintf('ALTER TABLE maxeme_invoice_part ADD COLUMN %s BOOLEAN DEFAULT 1 NOT NULL', $column));
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE maxeme_invoice_part DROP COLUMN charges_pst');
        $this->addSql('ALTER TABLE maxeme_invoice_part DROP COLUMN charges_gst');
    }
}
