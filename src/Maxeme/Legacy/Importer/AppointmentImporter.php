<?php

declare(strict_types=1);

namespace App\Maxeme\Legacy\Importer;

use App\Maxeme\Legacy\LegacyImporterInterface;
use App\Maxeme\Legacy\LegacyTableCopier;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Legacy `appointment` → maxeme_appointment, ids kept (after clients and vehicles).
 *
 * QA #38: an appointment of an earlier day still "new" or "in progress" in the old app was never
 * closed there; here a past appointment cannot be edited, so it would be stuck. It comes in as
 * Complete (the visit happened, or is long over).
 */
final class AppointmentImporter implements LegacyImporterInterface
{
    public function __construct(
        private readonly LegacyTableCopier $copier,
    ) {
    }

    public static function name(): string
    {
        return 'appointments';
    }

    public static function order(): int
    {
        return 60;
    }

    public function import(Connection $legacy, SymfonyStyle $io): int
    {
        return $this->copier->upsert('maxeme_appointment', $legacy->iterateAssociative(
            "SELECT id, client_id, vehicle_id, start_time, end_time,
                    CASE WHEN status IN ('new', 'in_progress') AND start_time < CURDATE() THEN 'complete' ELSE status END AS status,
                    note, last_updated
               FROM appointment ORDER BY id",
        ), ['start_time', 'end_time', 'last_updated']);
    }
}
