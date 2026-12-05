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
 * legacy `active` is a '1'/'0' string, and a year of 0 meant "not entered".
 *
 * QA #10 / #31: each row goes through LegacyVehicleFields, so the new Add / Edit Vehicle rules accept
 * it (N/A plates, bad VINs, "84436 MILE", impossible years); what had to be set aside becomes a
 * vehicle note. QA #30: "SOLD" in the make / model makes the vehicle inactive (sold), and of the
 * active vehicles sharing one VIN (the car sold and re-entered for its new owner) only the latest
 * stays active, so the VIN is not blocked and the history stays with each owner.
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
                "SELECT id, owner_id AS client_id, manufacturer, model, NULLIF(year, 0) AS year, vin, license_plate,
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
            // One active vehicle per VIN: the latest record; the earlier ones are the car's past owners.
            $groups = $local->fetchAllAssociative(
                "SELECT UPPER(vin) AS vin FROM maxeme_vehicle WHERE active = 1 AND vin IS NOT NULL AND vin <> '' GROUP BY UPPER(vin) HAVING COUNT(*) > 1",
            );
            $retired = 0;
            foreach ($groups as $group) {
                $ids = $local->fetchFirstColumn(
                    'SELECT id FROM maxeme_vehicle WHERE active = 1 AND UPPER(vin) = ? ORDER BY last_updated DESC, id DESC',
                    [$group['vin']],
                );
                $latest = (int) array_shift($ids);
                foreach ($ids as $id) {
                    $local->executeStatement('UPDATE maxeme_vehicle SET active = 0 WHERE id = ?', [(int) $id]);
                    $notes[(int) $id][] = sprintf('Same VIN as vehicle #%d, a later record (sold, or entered again): inactive.', $latest);
                    ++$retired;
                }
            }
            if ($retired > 0) {
                $io->note(sprintf('%d older vehicle records sharing a VIN with a later one were made inactive.', $retired));
            }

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
