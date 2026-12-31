<?php

declare(strict_types=1);

namespace App\Maxeme\Audit;

use App\Entity\AuditLog;
use App\Maxeme\Accounting\Money;
use App\Maxeme\Document\DocumentNumbers;
use App\Entity\ProductInventory;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\RepairOrderCharge;
use App\Maxeme\Entity\ServiceReminderQueueEntry;
use App\Maxeme\Enum\AppointmentStatus;
use App\Maxeme\Enum\InvoiceStatus;
use App\Maxeme\Enum\PhoneStatus;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Maxeme\Enum\ServiceLineType;
use App\Maxeme\Enum\ServiceReminderQueueStatus;
use App\Maxeme\Enum\WorkStatus;
use App\Service\AppSettings;
use App\Validation\StrictDate;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Attribute\AsTwigFunction;

/**
 * A repair order's History in words a shop worker reads (Asana 1221044157583925: "who changed what at
 * when"), instead of core's "RepairOrderJobLine #481 created.":
 *
 *   Added Parts line: Cecile Test Brake Pad × 2 to CECILE TEST BRAKE SERVICE
 *   Changed service CECILE TEST BRAKE SERVICE: Price 30.00 → 45.00
 *   Changed repair order: Status Estimate being built → Completed; Total 0.00 → 33.60
 *
 * Built when shown, from the row's before / after snapshot and the records it names (looked up now;
 * one deleted since is named by its snapshot only), so older rows read the same way. Times in a
 * snapshot are UTC and are shown in the shop's time. Rows of any other record keep core's summary.
 */
final class HistorySentence
{
    /** Bookkeeping that changes with every save and says nothing to the reader. */
    private const QUIET = ['lastUpdated', 'position', 'subtotal', 'chargeTotal', 'gst', 'pst', 'repairOrder', 'job', 'client', 'vehicle', 'statusBeforeInvoiced', 'lastModified', 'gstAmount', 'salesTax', 'updatedAt', 'sentBody', 'sentSubject', 'version'];

    /** Fields whose stored value is an enum with a label() the shop sees, per record type. */
    private const ENUMS = [
        'RepairOrder' => ['status' => RepairOrderStatus::class],
        'Appointment' => ['status' => AppointmentStatus::class],
        'RepairOrderJob' => ['workStatus' => WorkStatus::class],
        'Invoice' => ['status' => InvoiceStatus::class],
        'ServiceReminderQueueEntry' => ['status' => ServiceReminderQueueStatus::class, 'phoneStatus' => PhoneStatus::class],
    ];

    private string $entityType = '';

    private const NAME_GETTERS = ['getName', 'getFullName', 'getLabel', 'getTitle'];

    /** @var array<string, ?class-string> */
    private array $classes = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DocumentNumbers $numbers,
        #[Autowire(param: 'maxeme.timezone')]
        private readonly string $timezone,
    ) {
    }

    #[AsTwigFunction('history_sentence')]
    public function describe(AuditLog $log): string
    {
        $before = self::decode($log->getDataBefore());
        $after = self::decode($log->getDataAfter());
        $action = $log->getAction();
        $this->entityType = $log->getEntityType();

        // A named action (emailed, downloaded, printed…) wrote its own sentence: "Emailed
        // INV-015849.pdf to …" is kept, not read as an edit that changed nothing (Asana 1221190185019813).
        if (!\in_array($action, ['created', 'updated', 'deleted'], true) && $log->getEntityType() !== 'ServiceReminderQueueEntry') {
            return $log->getSummary();
        }

        $sentence = match ($log->getEntityType()) {
            'RepairOrderJobLine' => $this->line($log, $before, $after),
            'RepairOrderJob' => $this->named($action, 'service', $before['name'] ?? $after['name'] ?? $this->currentName($log), $before, $after, $after['price'] ?? null),
            'RepairOrderCharge' => $this->charge($log, $before, $after),
            'DeclinedWork' => self::declinedWork($action, $before, $after, $this->current($log)),
            'RepairOrderNote' => $action === 'created' ? 'Added note: ' . trim((string) ($after['text'] ?? $after['note'] ?? '')) : null,
            'RepairOrder' => match ($action) { 'created' => 'Created the repair order', 'updated' => self::pickedUp($before, $after) ?? $this->changed('Changed repair order', $before, $after), default => null },
            'Invoice' => $this->invoice($log, $before, $after),
            'RepairOrderInventoryReservation' => $this->hold($log, $action, $before, $after),
            'ServiceReminderQueueEntry' => $this->reminder($log, $before, $after),
            'ProductInventory' => $this->stock($log, $before, $after),
            'Appointment' => $this->named($action, 'appointment', $this->when($after['startTime'] ?? $before['startTime'] ?? null) ?? $this->currentWhen($log), $before, $after),
            default => null,
        };

        return $sentence !== null && trim($sentence) !== '' ? $sentence : $log->getSummary();
    }

    /** "Issued invoice INV-015844" / "Changed invoice INV-015844: Status Unpaid → Paid; Payment type → Cash". */
    private function invoice(AuditLog $log, array $before, array $after): ?string
    {
        $invoice = $this->current($log);
        $number = $invoice instanceof Invoice ? ' ' . $this->numbers->number($invoice) : '';

        return match ($log->getAction()) {
            'created' => 'Issued invoice' . $number,
            'deleted' => 'Deleted invoice' . $number,
            default => $this->changed('Changed invoice' . $number, $before, $after),
        };
    }

    /** The repair order's stock hold on a part: "Held in stock: Brake Pad × 1 (Shipped)" / "Released stock hold: Brake Pad × 1". */
    private function hold(AuditLog $log, string $action, array $before, array $after): ?string
    {
        $snapshot = $after + $before;
        $product = isset($snapshot['product']) ? $this->refName((string) $snapshot['product']) : null;
        $product ??= isset($snapshot['product_id']) ? $this->refName('ProductCore#' . (int) $snapshot['product_id']) : null;
        // An update records only what changed: the part is read off the hold itself.
        $current = $product === null ? $this->current($log) : null;
        if ($current !== null && method_exists($current, 'getProduct') && $current->getProduct() !== null) {
            $product = self::nameOf($current->getProduct());
        }
        $quantity = $snapshot['quantity'] ?? ($current !== null && method_exists($current, 'getQuantity') ? $current->getQuantity() : null);
        $what = trim(($product ?? 'a part') . ($quantity !== null ? ' × ' . self::number((string) $quantity) : ''));
        $bucket = static fn (mixed $value): string => ucfirst(str_replace('_', ' ', (string) $value));

        return match ($action) {
            'created' => sprintf('Held in stock: %s%s', $what, isset($snapshot['bucket']) ? ' (' . $bucket($snapshot['bucket']) . ')' : ''),
            'deleted' => 'Released stock hold: ' . $what,
            // "Moved stock hold: Brake Pad × 2: Sales hold → Approved" (the RO moved on), not "(no change)".
            default => isset($after['bucket']) && ($before['bucket'] ?? null) !== $after['bucket']
                ? sprintf('Moved stock hold: %s: %s → %s', $what, $bucket($before['bucket'] ?? ''), $bucket($after['bucket']))
                : $this->changed('Changed stock hold: ' . $what, array_intersect_key($before, ['quantity' => 1]), array_intersect_key($after, ['quantity' => 1])),
        };
    }

    /** "Added Parts line: Brake Pad × 2 to BRAKE SERVICE" / "Removed …" / "Changed …: Qty 1 → 2". */
    private function line(AuditLog $log, array $before, array $after): ?string
    {
        $current = $this->current($log);
        $snapshot = $after + $before;
        $type = ServiceLineType::tryFrom((string) ($snapshot['type'] ?? '')) ?? (\is_object($current) && method_exists($current, 'getType') ? $current->getType() : null);
        $item = $snapshot['itemName'] ?? null;
        foreach (['product', 'labour', 'govtFee'] as $ref) {
            $item ??= isset($snapshot[$ref]) ? $this->refName((string) $snapshot[$ref]) : null;
        }
        if ($item === null && \is_object($current) && method_exists($current, 'getItemLabel')) {
            $item = $current->getItemLabel();
        }
        $job = isset($snapshot['job']) ? $this->refName((string) $snapshot['job']) : null;
        if ($job === null && \is_object($current) && method_exists($current, 'getJob')) {
            $job = $current->getJob()->getName();
        }

        $what = trim(sprintf('%s line: %s', $type?->label() ?? 'A', $item ?? ''), ': ');
        $quantity = $after['quantity'] ?? $before['quantity'] ?? null;

        return match ($log->getAction()) {
            'created' => sprintf('Added %s%s%s', $what, $quantity !== null ? ' × ' . self::number((string) $quantity) : '', $job ? ' to ' . $job : ''),
            'deleted' => sprintf('Removed %s%s', $what, $job ? ' from ' . $job : ''),
            default => $this->changed(sprintf('Changed %s%s', $what, $job ? ' on ' . $job : ''), $before, $after),
        };
    }

    private function charge(AuditLog $log, array $before, array $after): ?string
    {
        $snapshot = $after + $before;
        $current = $this->current($log);
        $current = $current instanceof RepairOrderCharge ? $current : null;
        $kind = isset($snapshot['kind']) ? ucfirst(str_replace('_', ' ', (string) $snapshot['kind'])) : ($current?->getKind()->label() ?? 'Fee');
        $label = trim((string) ($snapshot['label'] ?? $current?->getLabel() ?? ''));

        return $this->named($log->getAction(), strtolower($kind), $label !== '' ? $label : null, $before, $after, $after['amount'] ?? null);
    }

    /** "Queued reminder: BRAKE SERVICE, due 02/28/2027" / "Changed reminder BRAKE SERVICE: Status Queued → Booked". */
    private function reminder(AuditLog $log, array $before, array $after): ?string
    {
        $current = $this->current($log);
        $service = $after['serviceName'] ?? $before['serviceName'] ?? ($current instanceof ServiceReminderQueueEntry ? $current->getServiceName() : null);
        $due = $this->when($after['dueAt'] ?? null);
        // The rule, template and catalogue service behind it never change on their own.
        $before = array_diff_key($before, ['rule' => 1, 'template' => 1, 'service' => 1]);
        $after = array_diff_key($after, ['rule' => 1, 'template' => 1, 'service' => 1]);

        return match ($log->getAction()) {
            'created' => sprintf('Queued reminder%s%s', $service ? ': ' . $service : '', $due ? ', due ' . substr($due, 0, 10) : ''),
            'deleted' => sprintf('Removed reminder%s', $service ? ': ' . $service : ''),
            'emailed' => sprintf('Emailed reminder%s%s', $service ? ' ' . $service : '', ($to = $after['email'] ?? ($current instanceof ServiceReminderQueueEntry ? $current->getEmail() : null)) ? ' to ' . $to : ''),
            default => $this->changed(sprintf('Changed reminder%s', $service ? ' ' . $service : ''), $before, $after),
        };
    }

    /** A part's stock count: "Changed stock of Brake Pad (PAD-1) at Main: Shipped 0 → 3; Received -3 → 0". */
    private function stock(AuditLog $log, array $before, array $after): ?string
    {
        $current = $this->current($log);
        $what = 'stock';
        if ($current instanceof ProductInventory) {
            $what .= sprintf(' of %s (%s)%s', $current->getProduct()->getName(), $current->getProduct()->getSku(), $current->getWarehouse() !== null ? ' at ' . $current->getWarehouse()->getName() : '');
        }

        return $this->changed(($log->getAction() === 'created' ? 'Started ' : 'Changed ') . $what, $before, $after);
    }

    /** "Added service: NAME (30.00)", "Removed service: NAME", "Changed service NAME: Price 30.00 → 45.00". */
    private function named(string $action, string $noun, ?string $name, array $before, array $after, mixed $amount = null): ?string
    {
        return match ($action) {
            'created' => sprintf('Added %s%s%s', $noun, $name ? ': ' . $name : '', $amount !== null ? ' (' . Money::rounded((string) $amount) . ')' : ''),
            'deleted' => sprintf('Removed %s%s', $noun, $name ? ': ' . $name : ''),
            default => $this->changed(sprintf('Changed %s%s', $noun, $name ? ' ' . $name : ''), $before, $after),
        };
    }

    /**
     * QA #35: Mark Picked Up on a paid (Invoiced) repair order only changes the status it returns to
     * on a refund, a field the history otherwise keeps quiet.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private static function pickedUp(array $before, array $after): ?string
    {
        return ($after['statusBeforeInvoiced'] ?? null) === 'completed_picked_up' && ($before['statusBeforeInvoiced'] ?? null) !== 'completed_picked_up' && !isset($after['status'])
            ? 'Marked picked up: the car has left (paid and locked, so it stays Invoiced)'
            : null;
    }

    /**
     * QA #46: "Declined: TIRE x4 (1,502.00), kept in Declined work" / "Added declined TIRE back to RO-015370".
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private static function declinedWork(string $action, array $before, array $after, ?object $current): ?string
    {
        $name = (string) ($after['name'] ?? $before['name'] ?? ($current instanceof \App\Maxeme\Entity\DeclinedWork ? $current->getName() : 'a service'));

        return match ($action) {
            'created' => sprintf('Declined by the customer: %s%s (%s before tax), kept in Declined work%s', $name,
                isset($after['quantity']) && (float) $after['quantity'] !== 1.0 ? ' x' . (float) $after['quantity'] : '',
                number_format((float) ($after['amount'] ?? 0), 2), !empty($after['reason']) ? ': ' . $after['reason'] : ''),
            'updated' => isset($after['carriedTo']) ? sprintf('Added declined work %s back to a repair order', $name) : null,
            'deleted' => sprintf('Removed declined work %s', $name),
            default => null,
        };
    }

    /** "$lead: Field before → after; …", or null when only bookkeeping changed. */
    private function changed(string $lead, array $before, array $after): ?string
    {
        $parts = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $field) {
            if (\in_array($field, self::QUIET, true)) {
                continue;
            }
            $from = $this->value($before[$field] ?? null, (string) $field);
            $to = $this->value($after[$field] ?? null, (string) $field);
            if ($from !== $to) {
                $parts[] = sprintf('%s %s → %s', self::label((string) $field), $from, $to);
            }
        }

        // Saved with nothing a reader would see change (45 → 45.00): say so, not "Changed".
        return $parts === [] ? (string) preg_replace('/^Changed\b/', 'Saved', $lead) . ' (no change)' : $lead . ': ' . implode('; ', $parts);
    }

    private function value(mixed $value, string $field = ''): string
    {
        return match (true) {
            $value === null || $value === '' => '—',
            isset(self::ENUMS[$this->entityType][$field]) && ($case = self::ENUMS[$this->entityType][$field]::tryFrom((string) $value)) !== null => $case->label(),
            preg_match('/price|amount|total|cost/i', $field) === 1 && is_numeric($value) => (string) Money::rounded((string) $value),
            \is_bool($value) => $value ? 'Yes' : 'No',
            \is_array($value) => (string) json_encode($value),
            \is_string($value) && preg_match('/^[A-Z]\w*#\d+$/', $value) === 1 => $this->refName($value) ?? $value,
            \is_string($value) && ($when = $this->when($value)) !== null => $when,
            \is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', $value) === 1 => self::number($value),
            \is_string($value) && preg_match('/^[a-z]+(_[a-z]+)+$|^[a-z]+$/', $value) === 1 => ucfirst(str_replace('_', ' ', $value)),
            default => (string) $value,
        };
    }

    /**
     * A logged reference as the shop reads it, for the Activity Log's Changes: "RepairOrder#4209"
     * → "RO-015375", "Invoice#12" → "INV-015849", any other record → its name. A record created in
     * the same save as the row was logged before it had an id ("RepairOrder#?"): it is read off
     * the logged record now (Asana 1221190185019813).
     */
    #[AsTwigFunction('audit_ref')]
    public function ref(AuditLog $log, string $field, string $value): string
    {
        if (preg_match('/^(\w+)#\?$/', $value, $m) === 1) {
            $current = $this->current($log);
            $getter = 'get' . ucfirst($field);
            $related = $current !== null && method_exists($current, $getter) ? $current->$getter() : null;
            if (!\is_object($related) || !method_exists($related, 'getId') || $related->getId() === null) {
                return $m[1] . ' (new)';
            }
            $value = $m[1] . '#' . $related->getId();
        }
        if (preg_match('/^(\w+)#(\d+)$/', $value, $m) !== 1) {
            return $value;
        }
        $class = $this->classFor($m[1]);
        $record = $class !== null ? $this->entityManager->find($class, (int) $m[2]) : null;

        return match (true) {
            $record instanceof RepairOrder => $this->numbers->repairOrderNumber($record),
            $record instanceof Invoice => $this->numbers->number($record),
            $record !== null => self::nameOf($record) ?? $value,
            default => $value,
        };
    }

    /** A UTC "Y-m-d H:i[:s]" from a snapshot, in the shop's time. */
    public function when(mixed $value): ?string
    {
        if (!\is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?/', $value) !== 1) {
            return null;
        }
        $moment = StrictDate::parseLoose($value, [], new \DateTimeZone('UTC'));

        return $moment?->setTimezone(AppSettings::withBcPermanentTime(new \DateTimeZone($this->timezone)))->format('m/d/Y g:i A');
    }

    /** "RepairOrderJob#12" → that record's name now, or null when it is gone or has none. */
    private function refName(string $ref): ?string
    {
        if (preg_match('/^(\w+)#(\d+)$/', $ref, $m) !== 1) {
            return null;
        }
        $class = $this->classFor($m[1]);
        $record = $class !== null ? $this->entityManager->find($class, (int) $m[2]) : null;

        return $record !== null ? self::nameOf($record) : null;
    }

    private function current(AuditLog $log): ?object
    {
        $class = $this->classFor($log->getEntityType());

        return $class !== null && $log->getEntityId() !== null ? $this->entityManager->find($class, $log->getEntityId()) : null;
    }

    private function currentName(AuditLog $log): ?string
    {
        $record = $this->current($log);

        return $record !== null ? self::nameOf($record) : null;
    }

    private function currentWhen(AuditLog $log): ?string
    {
        $record = $this->current($log);

        return $record !== null && method_exists($record, 'getStartTime') && $record->getStartTime() instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($record->getStartTime())->setTimezone(AppSettings::withBcPermanentTime(new \DateTimeZone($this->timezone)))->format('m/d/Y g:i A')
            : null;
    }

    private static function nameOf(object $record): ?string
    {
        foreach (self::NAME_GETTERS as $getter) {
            if (method_exists($record, $getter)) {
                $name = $record->$getter();
                if (\is_string($name) && trim($name) !== '') {
                    return trim($name);
                }
            }
        }

        return null;
    }

    /** @return class-string|null the shop's (else core's) entity with that short name */
    private function classFor(string $shortName): ?string
    {
        if (!\array_key_exists($shortName, $this->classes)) {
            $this->classes[$shortName] = null;
            foreach (['App\\Maxeme\\Entity\\', 'App\\Entity\\'] as $namespace) {
                if (class_exists($namespace . $shortName) && !$this->entityManager->getMetadataFactory()->isTransient($namespace . $shortName)) {
                    $this->classes[$shortName] = $namespace . $shortName;
                    break;
                }
            }
        }

        return $this->classes[$shortName];
    }

    /** "unitPrice" → "Unit price". */
    private static function label(string $field): string
    {
        $field = (string) preg_replace('/(?<=.)Quantity$/', '', $field);

        return ucfirst(strtolower((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $field)));
    }

    /** "2.0000" → "2", "45" → "45" (whole), "45.5" → "45.50". */
    private static function number(string $value): string
    {
        if (preg_match('/^-?\d+(\.0+)?$/', $value) === 1) {
            return (string) (int) $value;
        }

        return number_format((float) $value, 2, '.', '');
    }

    /** @return array<string, mixed> */
    private static function decode(?string $json): array
    {
        $data = json_decode($json ?? '', true);

        return \is_array($data) ? $data : [];
    }
}
