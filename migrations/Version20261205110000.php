<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QA #46: declined work, kept off the bill and added back later (maxeme_declined_work).
 */
final class Version20261205110000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    public function getDescription(): string
    {
        return 'Maxeme: maxeme_declined_work (declined services, for the follow-up list)';
    }

    public function up(Schema $schema): void
    {
        if ($this->tableExists('maxeme_declined_work')) {
            return;
        }
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('CREATE TABLE maxeme_declined_work (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, repair_order_id INTEGER NOT NULL, service_id INTEGER DEFAULT NULL, carried_to_id INTEGER DEFAULT NULL, name VARCHAR(255) NOT NULL, quantity NUMERIC(10, 2) NOT NULL, price NUMERIC(10, 2) NOT NULL, amount NUMERIC(10, 2) NOT NULL, line_items CLOB NOT NULL, declined_at DATETIME NOT NULL, reason VARCHAR(255) DEFAULT NULL, carried_at DATETIME DEFAULT NULL, CONSTRAINT FK_MX_DW_RO FOREIGN KEY (repair_order_id) REFERENCES maxeme_repair_order (id) ON DELETE CASCADE, CONSTRAINT FK_MX_DW_SERVICE FOREIGN KEY (service_id) REFERENCES maxeme_service (id) ON DELETE SET NULL, CONSTRAINT FK_MX_DW_CARRIED FOREIGN KEY (carried_to_id) REFERENCES maxeme_repair_order (id) ON DELETE SET NULL)');
        } else {
            $this->addSql('CREATE TABLE maxeme_declined_work (id INT AUTO_INCREMENT NOT NULL, repair_order_id INT NOT NULL, service_id INT DEFAULT NULL, carried_to_id INT DEFAULT NULL, name VARCHAR(255) NOT NULL, quantity NUMERIC(10, 2) NOT NULL, price NUMERIC(10, 2) NOT NULL, amount NUMERIC(10, 2) NOT NULL, line_items JSON NOT NULL, declined_at DATETIME NOT NULL, reason VARCHAR(255) DEFAULT NULL, carried_at DATETIME DEFAULT NULL, PRIMARY KEY(id), CONSTRAINT FK_MX_DW_RO FOREIGN KEY (repair_order_id) REFERENCES maxeme_repair_order (id) ON DELETE CASCADE, CONSTRAINT FK_MX_DW_SERVICE FOREIGN KEY (service_id) REFERENCES maxeme_service (id) ON DELETE SET NULL, CONSTRAINT FK_MX_DW_CARRIED FOREIGN KEY (carried_to_id) REFERENCES maxeme_repair_order (id) ON DELETE SET NULL) DEFAULT CHARACTER SET utf8mb4');
        }
        $this->addSql('CREATE INDEX IDX_MX_DW_RO ON maxeme_declined_work (repair_order_id)');
        $this->addSql('CREATE INDEX IDX_MX_DW_SERVICE ON maxeme_declined_work (service_id)');
        $this->addSql('CREATE INDEX IDX_MX_DW_CARRIED ON maxeme_declined_work (carried_to_id)');
        $this->addSql('CREATE INDEX idx_maxeme_declined_work_declined_at ON maxeme_declined_work (declined_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE maxeme_declined_work');
    }
}
