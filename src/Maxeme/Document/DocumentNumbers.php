<?php

declare(strict_types=1);

namespace App\Maxeme\Document;

use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\RepairOrder;
use App\Service\AppSettings;
use App\Service\Document\DocumentPrefixCatalogue;

/**
 * A document's number as shown, printed and emailed: its prefix (Config › Settings › Doc Prefixes)
 * and the invoice id padded to 6 digits, e.g. "INV-001482" / "WO-001482". The prefix is not
 * stored with the document, so changing it renumbers every document of that kind on screen.
 */
final class DocumentNumbers
{
    /** The Doc Prefixes screen's fields, in order. */
    public const PREFIX_KEYS = [
        MaxemeDocumentPrefixProvider::REPAIR_ORDER,
        MaxemeDocumentPrefixProvider::WORK_ORDER,
        'invoice_number_prefix',
        'quote_number_prefix',
    ];

    public function __construct(
        private readonly AppSettings $appSettings,
        private readonly DocumentPrefixCatalogue $prefixes,
    ) {
    }

    /** The prefix in force for an app_setting key: the saved one, else the registered default. */
    public function prefix(string $key): string
    {
        $saved = $this->appSettings->get($key);

        // '0' is a prefix too (#854): `?:` read it as blank and showed the default while "0" was stored.
        return $saved !== null && $saved !== '' ? $saved : (string) $this->prefixes->get($key)?->defaultPrefix;
    }

    /**
     * "INV-001482"; blank while the invoice is not saved. A number typed in replaces it: the
     * invoice's own for the invoice, its repair order's work order number for the work order.
     */
    public function number(Invoice $invoice, DocumentKind $kind = DocumentKind::Invoice): string
    {
        return self::customNumber($invoice, $kind) ?? ($invoice->isSaved() ? $this->automaticNumber($invoice, $kind) : '');
    }

    /**
     * number() for many invoices of one kind (a CSV export): the prefix is read once, not per row.
     * Read per row, the settings cache lookups pile up in dev's traceable cache and a 15 000-row
     * export ran out of memory.
     *
     * @return \Closure(Invoice): string
     */
    public function numberer(DocumentKind $kind = DocumentKind::Invoice): \Closure
    {
        $prefix = $this->prefix($kind->prefixKey());

        return static fn (Invoice $invoice): string => self::customNumber($invoice, $kind) ?? ($invoice->isSaved() ? $prefix . $invoice->getDisplayedId() : '');
    }

    /** The number typed in, if any: the invoice's own for the invoice, its repair order's work order number for the work order. */
    private static function customNumber(Invoice $invoice, DocumentKind $kind): ?string
    {
        return match ($kind) {
            DocumentKind::Invoice => $invoice->getCustomNumber(),
            DocumentKind::WorkOrder => $invoice->getRepairOrder()?->getWorkOrderNumber(),
            DocumentKind::Quote => null,
        };
    }

    /** The number it has when none is typed in: "INV-001482" / "WO-001482". */
    public function automaticNumber(Invoice $invoice, DocumentKind $kind = DocumentKind::Invoice): string
    {
        return $this->prefix($kind->prefixKey()) . $invoice->getDisplayedId();
    }

    /**
     * "RO-000042", or its quote's "QO-000042" / work order's "WO-000042" (a repair order has
     * one of each, numbered as it is; a work order number typed in replaces the automatic one); blank
     * while the repair order is not saved.
     */
    public function repairOrderNumber(RepairOrder $repairOrder, ?DocumentKind $kind = null): string
    {
        if ($repairOrder->getId() === null) {
            return '';
        }
        if ($kind === DocumentKind::WorkOrder && $repairOrder->getWorkOrderNumber() !== null) {
            return $repairOrder->getWorkOrderNumber();
        }

        return $this->automaticRepairOrderNumber($repairOrder, $kind);
    }

    /** The number it has when none is typed in: "RO-000042" / "QO-000042" / "WO-000042". */
    public function automaticRepairOrderNumber(RepairOrder $repairOrder, ?DocumentKind $kind = null): string
    {
        return $this->prefix($kind?->prefixKey() ?? MaxemeDocumentPrefixProvider::REPAIR_ORDER) . str_pad((string) $repairOrder->getId(), 6, '0', \STR_PAD_LEFT);
    }

    /** "INV-001482.pdf" */
    public function filename(Invoice $invoice, DocumentKind $kind): string
    {
        return sprintf('%s.pdf', $this->number($invoice, $kind));
    }

    /** "Invoice INV-001482" / "Work Order WO-001482" */
    public function emailSubject(Invoice $invoice, DocumentKind $kind): string
    {
        return sprintf('%s %s', $kind->emailTitle(), $this->number($invoice, $kind));
    }
}
