<?php

declare(strict_types=1);

namespace App\Maxeme\Accounting;

use App\Maxeme\Entity\RepairOrderJob;
use App\Maxeme\Entity\RepairOrderJobLine;

/**
 * Freezes what a repair order service and its lines are taxed by (LineTax), like paper: a service
 * takes its catalogue service's Tax Class, and a line its labour's / fee's class or its product's
 * sales tax code, when it is added (or when it is pointed at another service or item), and keeps
 * them. A later change to a Tax Class or a product's code never re-taxes a repair order.
 */
final class RepairOrderTaxFreezer
{
    public function __construct(
        private readonly PartTaxes $partTaxes,
    ) {
    }

    /** @return array{service: int|null, lines: array<int, int|null>} what to hand to freeze() after the service is edited */
    public static function snapshot(RepairOrderJob $job): array
    {
        $lines = [];
        foreach ($job->getLines() as $line) {
            if ($line->getId() !== null) {
                $lines[$line->getId()] = $line->getItemId();
            }
        }

        return ['service' => $job->getService()?->getId(), 'lines' => $lines];
    }

    /**
     * @param array{service: int|null, lines: array<int, int|null>}|null $before snapshot() taken before the edit; null for a new service
     */
    public function freeze(RepairOrderJob $job, ?array $before): void
    {
        if ($before === null || $before['service'] !== $job->getService()?->getId()) {
            $job->setTax(LineTax::of($job->getService()?->getTaxClass()));
        }
        foreach ($job->getLines() as $line) {
            $id = $line->getId();
            if ($before === null || $id === null || !array_key_exists($id, $before['lines']) || $before['lines'][$id] !== $line->getItemId()) {
                $line->setTax(LineTax::ofLine($line, $job->getTax(), $this->partTaxes));
            }
        }
    }
}
