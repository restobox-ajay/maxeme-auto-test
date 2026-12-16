<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * QA 888: maxeme_service.deleted tells a deleted service from one that is only switched off, so
 * deleting a category no longer strips it from services that can still be switched back on.
 * Deleting a service empties its lines: an inactive service with none is taken to be deleted (an
 * inactive one that still has lines is only switched off).
 */
final class Version20261216110000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    public function getDescription(): string
    {
        return 'Maxeme: maxeme_service.deleted (deleted as against switched off)';
    }

    public function up(Schema $schema): void
    {
        if (!$this->columnExists('maxeme_service', 'deleted')) {
            $this->addSql('ALTER TABLE maxeme_service ADD COLUMN deleted BOOLEAN DEFAULT 0 NOT NULL');
        }
        $this->addSql('UPDATE maxeme_service SET deleted = 1 WHERE active = 0 AND id NOT IN (SELECT service_id FROM maxeme_service_line)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE maxeme_service DROP COLUMN deleted');
    }
}
