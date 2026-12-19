<?php

declare(strict_types=1);

namespace App\Maxeme\Legacy\Importer;

use App\Maxeme\Legacy\LegacyImporterInterface;
use App\Maxeme\Legacy\LegacyTableCopier;
use App\Maxeme\Legacy\LegacyVehicleFields;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Legacy `vehicles` → maxeme_vehicle, ids kept (after clients: every vehicle has an owner). The
 * legacy `active` is a '1'/'0' string.
 *
 * #607 (owner decision): every value is imported exactly as typed (LegacyVehicleFields): no plate,
 * VIN, make, model, mileage or year is corrected or blanked, and no vehicle is made inactive because
 * it shares a VIN with another (the car sold to a new owner: both owners' records stay active).
 */
final class VehicleImporter implements LegacyImporterInterface
{
    private const NOTE_PREFIX = 'Imported from the old app: ';

    public function __construct(
        private readonly LegacyTableCopier $copier,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public static function name(): string
    {
        return 'vehicles';
    }

    public static function order(): int
    {
        return 30;
    }

    public function import(Connection $legacy, SymfonyStyle $io): int
    {
        $notes = [];
        $rows = (static function () use ($legacy, &$notes): \Generator {
            $result = $legacy->iterateAssociative(
                "SELECT id, owner_id AS client_id, manufacturer, model, year, vin, license_plate,
                        mileage, 'km' AS mileage_unit, color, note, active = '1' AS active, last_updated
                   FROM vehicles ORDER BY id",
            );
            foreach ($result as $row) {
                [$row, $lines] = LegacyVehicleFields::clean($row);
                if ($lines !== []) {
                    $notes[(int) $row['id']] = $lines;
                }
                yield $row;
            }
        })();
        $count = $this->copier->upsert('maxeme_vehicle', $rows, ['last_updated']);

        $local = $this->entityManager->getConnection();
        $local->transactional(function (Connection $local) use ($notes, $io): void {
            $at = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
            foreach ($notes as $vehicle => $lines) {
                $text = self::NOTE_PREFIX . implode(' ', $lines);
                $local->executeStatement(
                    'INSERT INTO maxeme_vehicle_note (vehicle_id, user_name, text, created_at)
                     SELECT ?, NULL, ?, ? WHERE NOT EXISTS (SELECT 1 FROM maxeme_vehicle_note WHERE vehicle_id = ? AND text = ?)',
                    [$vehicle, $text, $at, $vehicle, $text],
                );
            }
            if ($notes !== []) {
                $io->note(sprintf('%d vehicles had old values the new rules refuse: kept in a vehicle note.', count($notes)));
            }
        });

        return $count;
    }
}
