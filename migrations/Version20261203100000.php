<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The services of a completed, picked-up or invoiced repair order are Done (Asana 1221044157583917):
 * RepairOrder now keeps them so; this brings the ones finished before in line.
 */
final class Version20261203100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Maxeme: services of finished repair orders are Done';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE maxeme_repair_order_job SET work_status = 'done' WHERE work_status <> 'done' AND repair_order_id IN (SELECT id FROM maxeme_repair_order WHERE status IN ('completed', 'completed_picked_up', 'invoiced'))");
    }

    public function down(Schema $schema): void
    {
        // Which services were set by hand is not known any more: nothing to undo.
    }
}
