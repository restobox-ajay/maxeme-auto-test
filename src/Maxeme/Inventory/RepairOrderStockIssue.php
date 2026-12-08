<?php

declare(strict_types=1);

namespace App\Maxeme\Inventory;

use App\Entity\InvoiceInventoryReservation;
use App\Entity\ProductCore;
use App\Entity\ProductInventory;
use App\Entity\Warehouse;
use App\Maxeme\Entity\RepairOrderInventoryReservation;
use App\Maxeme\Document\DocumentNumbers;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Enum\InvoiceStatus;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Maxeme\Enum\ServiceLineType;
use App\Maxeme\Repository\InvoiceRepository;
use App\Service\QuantityScale;
use App\Service\WarehouseFulfillmentRegionService;
use Doctrine\ORM\EntityManagerInterface;
use InventoryDepthBundle\Entity\InventoryDetail;
use InventoryDepthBundle\Entity\InventoryMovement;
use InventoryDepthBundle\Entity\InventoryMovementGroup;
use InventoryDepthBundle\Movement\AutomaticSourcePicker;
use InventoryDepthBundle\Movement\DetailKey;
use InventoryDepthBundle\Movement\MovementRequest;
use InventoryDepthBundle\Movement\StockMovementService;
use InventoryDepthBundle\Repository\InventoryDetailRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A repair order's parts leave the stock when its invoice is issued, and come back when that is
 * undone (F15, the user's rule of 2026-11-21):
 *
 *   - the repair order has an invoice that is not cancelled, and is not Cancelled itself
 *       → every part on its services' lines leaves the stock (available → out), whether or not the
 *         line is charged through: the part was used either way ("part of a service");
 *   - every invoice is cancelled or deleted, or the repair order is Cancelled
 *       → what was taken comes back (in → available).
 *
 * Into core's `sold` status and the Shipped bucket, the way core's own shipments book an invoice's
 * goods (ShipmentService): the stock grid reads "Shipped 3, Received 0" (Asana "Inventory page shows
 * used parts as Received −3"), and On hand, the stock value and the Reconciliation, which take sold
 * units off, go down with it (QA #24: "Invoice … (part of a service) −1"). Coming back is the
 * reverse: sold → available, Shipped down.
 *
 * Parts issued by older versions left the stock as a plain withdrawal (out of the detail, off
 * Received); they come back the same way, and app:maxeme:sync-repair-order-stock turns them into
 * the shipped form (shipWithdrawn()).
 *
 * It is a reconcile, not a one-off: what should be out is compared with what this repair order's
 * own movements took out so far, and only the difference moves. So a part added, removed or
 * changed after the invoice was issued is followed too. Each is a core `ship` movement with the
 * invoice number as its reference and `maxeme-ro-{id}-` as the start of its operation key, which
 * is how its total is found again.
 *
 * Only what is on the shelf can be taken: a part with too little stock takes what there is, and
 * the rest is taken by a later reconcile once stock is received.
 */
final class RepairOrderStockIssue
{
    /** @param array{region: string} $warehouse */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StockMovementService $movements,
        private readonly AutomaticSourcePicker $picker,
        private readonly InventoryDetailRepository $details,
        private readonly WarehouseFulfillmentRegionService $warehouses,
        private readonly InvoiceRepository $invoices,
        private readonly DocumentNumbers $numbers,
        private readonly Security $security,
        #[Autowire(param: 'maxeme.warehouse')]
        private readonly array $warehouse,
    ) {
    }

    /** The invoice its parts are out under (its newest one not cancelled), or null when they should be on the shelf. */
    public function issuingInvoice(RepairOrder $repairOrder): ?Invoice
    {
        if ($repairOrder->getStatus() === RepairOrderStatus::Cancelled) {
            return null;
        }

        // The newest not cancelled, else the newest: so a cancelled one here means all are.
        $invoice = $this->invoices->findCurrentForRepairOrder($repairOrder);

        return $invoice?->getStatus() === InvoiceStatus::Cancelled ? null : $invoice;
    }

    public function sync(RepairOrder $repairOrder): void
    {
        $id = $repairOrder->getId();
        $warehouse = $this->warehouses->warehouseForRegionName($this->warehouse['region']);
        if ($id === null || !$warehouse instanceof Warehouse) {
            return;
        }

        $invoice = $this->issuingInvoice($repairOrder);

        /** @var array<int, array{product: ProductCore, quantity: string}> $wanted */
        $wanted = [];
        if ($invoice !== null) {
            foreach ($repairOrder->getJobs() as $job) {
                foreach ($job->getLines() as $line) {
                    $product = $line->getProduct();
                    if ($line->getType() === ServiceLineType::Part && $product !== null && $product->getId() !== null) {
                        $key = $product->getId();
                        $wanted[$key] = ['product' => $product, 'quantity' => QuantityScale::add($wanted[$key]['quantity'] ?? '0', QuantityScale::canonical($line->getQuantity()))];
                    }
                }
            }
        }

        [$issued, $soldIssued] = $this->issuedByProduct($id);
        $roNumber = $this->numbers->repairOrderNumber($repairOrder);
        // The invoice the parts went out under, or the cancelled one they come back from.
        $document = $invoice ?? $this->invoices->findCurrentForRepairOrder($repairOrder);
        $reference = $document !== null ? $this->numbers->number($document) : $roNumber;
        $actor = $this->security->getUser()?->getUserIdentifier();

        $out = MovementRequest::of(InventoryMovementGroup::TYPE_SHIP, self::operationKey($id), sprintf('Parts used on repair order %s (invoice issued)', $roNumber), $actor, $reference);
        $back = MovementRequest::of(InventoryMovementGroup::TYPE_SHIP, self::operationKey($id), sprintf('Parts back in stock from repair order %s (invoice cancelled or part removed)', $roNumber), $actor, $reference);

        foreach (array_unique([...array_keys($wanted), ...array_keys($issued)]) as $productId) {
            $product = $wanted[$productId]['product'] ?? $this->entityManager->find(ProductCore::class, $productId);
            if (!$product instanceof ProductCore) {
                continue;
            }
            $difference = QuantityScale::sub($wanted[$productId]['quantity'] ?? '0', $issued[$productId] ?? '0');

            if (QuantityScale::compare($difference, 0) > 0) {
                $onShelf = '0';
                foreach ($this->details->pickableRows($product, $warehouse) as $row) {
                    $onShelf = QuantityScale::add($onShelf, QuantityScale::canonical($row->getQuantity()));
                }
                $take = QuantityScale::compare($difference, $onShelf) <= 0 ? $difference : $onShelf;
                // From the rows core's own picker would take (earliest expiry, then bin order).
                foreach (QuantityScale::compare($take, 0) > 0 ? $this->picker->plan($product, $warehouse, $take) : [] as $step) {
                    $row = $step['detail'];
                    $from = new DetailKey($warehouse, $row->getLocation(), $row->getLot(), $row->getSerial(), InventoryDetail::STATUS_AVAILABLE);
                    $out->move($product, $from, $from->forStatus(InventoryDetail::STATUS_SOLD), $step['quantity']);
                }
            } elseif (QuantityScale::compare($difference, 0) < 0) {
                $returning = QuantityScale::sub('0', $difference);
                // What went out as sold comes back from sold; the rest (issued by an older version
                // as a plain withdrawal) is received back as it left.
                $fromSold = $soldIssued[$productId] ?? '0';
                $fromSold = QuantityScale::compare($fromSold, $returning) < 0 ? $fromSold : $returning;
                foreach (QuantityScale::compare($fromSold, 0) > 0 ? $this->soldRows($product, $warehouse) : [] as $row) {
                    if (QuantityScale::compare($fromSold, 0) <= 0) {
                        break;
                    }
                    $have = QuantityScale::canonical($row->getQuantity());
                    $step = QuantityScale::compare($fromSold, $have) <= 0 ? $fromSold : $have;
                    $from = new DetailKey($warehouse, null, $row->getLot(), $row->getSerial(), InventoryDetail::STATUS_SOLD);
                    $back->move($product, $from, $from->forStatus(InventoryDetail::STATUS_AVAILABLE), $step);
                    $fromSold = QuantityScale::sub($fromSold, $step);
                    $returning = QuantityScale::sub($returning, $step);
                }
                if (QuantityScale::compare($returning, 0) > 0) {
                    $back->receive($product, new DetailKey($warehouse), $returning);
                }
            }
        }

        foreach ([$back, $out] as $request) {
            if (!$request->isEmpty()) {
                $this->movements->apply($request);
                $this->shippedFollows($request, $warehouse);
            }
        }
    }

    /**
     * Shipped follows what moved into sold (up) and out of it (down). Received does not move:
     * core leaves a crossing into sold to the document that billed it (MovementRequest::receivedDelta()).
     */
    private function shippedFollows(MovementRequest $request, Warehouse $warehouse): void
    {
        $delta = [];
        $products = [];
        foreach ($request->lines() as $line) {
            $id = (int) $line['product']->getId();
            $products[$id] = $line['product'];
            if ($line['to'] instanceof DetailKey && $line['to']->status === InventoryDetail::STATUS_SOLD) {
                $delta[$id] = QuantityScale::add($delta[$id] ?? '0', QuantityScale::canonical($line['quantity']));
            }
            if ($line['from'] instanceof DetailKey && $line['from']->status === InventoryDetail::STATUS_SOLD) {
                $delta[$id] = QuantityScale::sub($delta[$id] ?? '0', QuantityScale::canonical($line['quantity']));
            }
        }
        foreach ($delta as $id => $quantity) {
            $row = $this->entityManager->getRepository(ProductInventory::class)->findOneBy(['product' => $products[$id], 'warehouse' => $warehouse]);
            if ($row !== null && QuantityScale::compare($quantity, 0) !== 0) {
                $row->adjustShipped($quantity)->touch();
            }
        }
        $this->entityManager->flush();
    }

    /** @return list<InventoryDetail> this product's sold rows in the warehouse, oldest first */
    private function soldRows(ProductCore $product, Warehouse $warehouse): array
    {
        return $this->entityManager->getRepository(InventoryDetail::class)->createQueryBuilder('d')
            ->where('d.product = :product AND d.warehouse = :warehouse AND d.status = :sold AND d.quantity > 0')
            ->setParameter('product', $product)->setParameter('warehouse', $warehouse)
            ->setParameter('sold', InventoryDetail::STATUS_SOLD)
            ->orderBy('d.id', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * Parts issued by older versions as a plain withdrawal (out of the detail, off Received) are
     * turned into the shipped form: put in `sold` with Received given back and Shipped up by the
     * same amount, so Available, On hand and the Reconciliation stay as they are and the grid reads
     * "Shipped n" rather than "Received −n". Safe to run again. Returns how many products changed.
     */
    public function shipWithdrawn(): int
    {
        $warehouse = $this->warehouses->warehouseForRegionName($this->warehouse['region']);
        if (!$warehouse instanceof Warehouse) {
            return 0;
        }

        $changed = [];
        foreach ($this->entityManager->getRepository(RepairOrder::class)->findBy(['holdsStock' => true]) as $repairOrder) {
            $id = $repairOrder->getId();
            if ($id === null) {
                continue;
            }
            [$issued, $sold] = $this->issuedByProduct($id);
            $request = null;
            foreach ($issued as $productId => $total) {
                $withdrawn = QuantityScale::sub($total, $sold[$productId] ?? '0');
                $product = $this->entityManager->find(ProductCore::class, $productId);
                if (QuantityScale::compare($withdrawn, 0) <= 0 || !$product instanceof ProductCore) {
                    continue;
                }
                $request ??= MovementRequest::of(InventoryMovementGroup::TYPE_SHIP, self::operationKey($id), sprintf('Parts used on repair order %s counted as shipped', $this->numbers->repairOrderNumber($repairOrder)), null, $this->numbers->repairOrderNumber($repairOrder));
                $request->receive($product, new DetailKey($warehouse, null, null, null, InventoryDetail::STATUS_SOLD), $withdrawn);
                $row = $this->entityManager->getRepository(ProductInventory::class)->findOneBy(['product' => $product, 'warehouse' => $warehouse]);
                $row?->setReceivedQuantity(QuantityScale::add($row->getReceivedQuantity(), $withdrawn))->touch();
                $changed[$productId] = true;
            }
            if ($request !== null) {
                $this->movements->apply($request);
                $this->shippedFollows($request, $warehouse);
            }
        }

        return \count($changed);
    }

    /**
     * QA 680: what this repair order has taken out of the stock so far, per product id.
     *
     * @return array<int, string>
     */
    public function issuedFor(RepairOrder $repairOrder): array
    {
        return $repairOrder->getId() !== null ? $this->issuedByProduct($repairOrder->getId())[0] : [];
    }

    /**
     * What this repair order's movements have taken out of the stock so far, per product, and how
     * much of that is in `sold`: into sold or out to nowhere counts up, out of sold or in from
     * nowhere counts down (a withdrawal turned into sold by shipWithdrawn() nets to nothing).
     *
     * @return array{0: array<int, string>, 1: array<int, string>} [total, sold]
     */
    private function issuedByProduct(int $repairOrderId): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(m.product) AS product', 'm.quantity AS quantity', 'f.status AS fromStatus', 't.status AS toStatus')
            ->from(InventoryMovement::class, 'm')
            ->join('m.group', 'g')
            ->leftJoin('m.fromDetail', 'f')
            ->leftJoin('m.toDetail', 't')
            ->where('g.clientOperationId LIKE :prefix')
            ->setParameter('prefix', self::operationPrefix($repairOrderId) . '%')
            ->getQuery()
            ->getArrayResult();

        $issued = [];
        $sold = [];
        foreach ($rows as $row) {
            $product = (int) $row['product'];
            $quantity = QuantityScale::canonical((string) $row['quantity']);
            $from = $row['fromStatus'];
            $to = $row['toStatus'];
            if ($to === InventoryDetail::STATUS_SOLD || ($from !== null && $to === null)) {
                $issued[$product] = QuantityScale::add($issued[$product] ?? '0', $quantity);
            }
            if ($from === InventoryDetail::STATUS_SOLD || ($from === null && $to !== null)) {
                $issued[$product] = QuantityScale::sub($issued[$product] ?? '0', $quantity);
            }
            if ($to === InventoryDetail::STATUS_SOLD) {
                $sold[$product] = QuantityScale::add($sold[$product] ?? '0', $quantity);
            }
            if ($from === InventoryDetail::STATUS_SOLD) {
                $sold[$product] = QuantityScale::sub($sold[$product] ?? '0', $quantity);
            }
        }

        return [$issued, $sold];
    }

    private static function operationPrefix(int $repairOrderId): string
    {
        return sprintf('maxeme-ro-%d-', $repairOrderId);
    }

    private static function operationKey(int $repairOrderId): string
    {
        return self::operationPrefix($repairOrderId) . bin2hex(random_bytes(12));
    }
}
