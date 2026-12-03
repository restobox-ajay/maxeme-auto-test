<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A service reminder remembers the appointment that booked it (Asana 1221044157583929), so the
 * Reminders' Appointment column links to it. Booked ones from before get the first appointment of the
 * same client and vehicle on another repair order starting after the reminder was queued.
 */
final class Version20261203110000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    public function getDescription(): string
    {
        return 'Maxeme: maxeme_service_reminder_queue.booked_appointment_id';
    }

    public function up(Schema $schema): void
    {
        if (!$this->columnExists('maxeme_service_reminder_queue', 'booked_appointment_id')) {
            $this->addSql('ALTER TABLE maxeme_service_reminder_queue ADD COLUMN booked_appointment_id INTEGER DEFAULT NULL REFERENCES maxeme_appointment (id) ON DELETE SET NULL');
            $this->addSql('CREATE INDEX IDX_mx_reminder_queue_booked_appt ON maxeme_service_reminder_queue (booked_appointment_id)');
        }
        $this->addSql("UPDATE maxeme_service_reminder_queue SET booked_appointment_id = (
            SELECT a.id FROM maxeme_appointment a
            WHERE a.client_id = maxeme_service_reminder_queue.client_id AND a.vehicle_id = maxeme_service_reminder_queue.vehicle_id
              AND (a.repair_order_id IS NULL OR maxeme_service_reminder_queue.repair_order_id IS NULL OR a.repair_order_id <> maxeme_service_reminder_queue.repair_order_id)
              AND a.start_time >= maxeme_service_reminder_queue.queued_at
            ORDER BY a.id LIMIT 1)
            WHERE status = 'booked' AND booked_appointment_id IS NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS IDX_mx_reminder_queue_booked_appt');
        $this->addSql('ALTER TABLE maxeme_service_reminder_queue DROP COLUMN booked_appointment_id');
    }
}
