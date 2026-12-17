<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * #926: a part on an appointment invoice takes a fractional quantity (1.5), like every other line
 * (NUMERIC(14, 4), the repair order line's own type). The quantity was an INTEGER column, so the builder
 * cast it to a whole number: 1.5 was stored as 1. Every stored whole quantity keeps its value.
 *
 * Production SQLite (3.26) has no ALTER COLUMN and no DROP COLUMN, so the table is rebuilt.
 */
final class Version20261217140000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    public function getDescription(): string
    {
        return 'Invoice parts: quantity is a NUMERIC(14, 4), not an integer';
    }

    public function up(Schema $schema): void
    {
        if (!$this->tableExists('maxeme_invoice_part') || $this->quantityIsDecimal()) {
            return;
        }

        $this->rebuild('NUMERIC(14, 4) DEFAULT 1 NOT NULL', 'CAST(quantity AS NUMERIC)');
    }

    public function down(Schema $schema): void
    {
        $this->rebuild('INTEGER DEFAULT 1 NOT NULL', 'CAST(ROUND(quantity) AS INTEGER)');
    }

    private function quantityIsDecimal(): bool
    {
        foreach ($this->connection->fetchAllAssociative('PRAGMA table_info(maxeme_invoice_part)') as $column) {
            if ($column['name'] === 'quantity') {
                return stripos((string) $column['type'], 'NUMERIC') === 0;
            }
        }

        return true;
    }

    private function rebuild(string $quantityDefinition, string $quantityCopy): void
    {
        $columns = 'id, created_on, name, quantity, unit_price, sale_price, invoice_id, part_id, service_line_id, product_id, charges_gst, charges_pst';
        $this->addSql(sprintf('CREATE TABLE maxeme_invoice_part__new (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, created_on DATETIME NOT NULL, name VARCHAR(255) DEFAULT NULL, quantity %s, unit_price NUMERIC(10, 2) DEFAULT NULL, sale_price NUMERIC(10, 2) DEFAULT NULL, invoice_id INTEGER NOT NULL, part_id INTEGER DEFAULT NULL, service_line_id INTEGER DEFAULT NULL, product_id INTEGER DEFAULT NULL REFERENCES product_core (id) ON DELETE SET NULL, charges_gst BOOLEAN DEFAULT 1 NOT NULL, charges_pst BOOLEAN DEFAULT 1 NOT NULL, CONSTRAINT FK_E7218C822989F1FD FOREIGN KEY (invoice_id) REFERENCES maxeme_invoice (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_E7218C824CE34BEC FOREIGN KEY (part_id) REFERENCES maxeme_part (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_E7218C8282FF27DE FOREIGN KEY (service_line_id) REFERENCES maxeme_invoice_service (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)', $quantityDefinition));
        $this->addSql(sprintf('INSERT INTO maxeme_invoice_part__new (%s) SELECT id, created_on, name, %s, unit_price, sale_price, invoice_id, part_id, service_line_id, product_id, charges_gst, charges_pst FROM maxeme_invoice_part', $columns, $quantityCopy));
        $this->addSql('DROP TABLE maxeme_invoice_part');
        $this->addSql('ALTER TABLE maxeme_invoice_part__new RENAME TO maxeme_invoice_part');
        $this->addSql('CREATE INDEX IDX_E7218C822989F1FD ON maxeme_invoice_part (invoice_id)');
        $this->addSql('CREATE INDEX IDX_E7218C824CE34BEC ON maxeme_invoice_part (part_id)');
        $this->addSql('CREATE INDEX IDX_E7218C8282FF27DE ON maxeme_invoice_part (service_line_id)');
        $this->addSql('CREATE INDEX IDX_E7218C824584665A ON maxeme_invoice_part (product_id)');
    }
}
