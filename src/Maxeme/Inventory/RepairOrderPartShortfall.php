<?php

declare(strict_types=1);

namespace App\Maxeme\Inventory;

use App\Entity\ProductCore;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Enum\ServiceLineType;
use App\Maxeme\Listing\ItemLabel;
use App\Maxeme\Listing\PartSearch;
use App\Service\QuantityScale;

/**
 * QA 680: 3 of a part went on a repair order with 1 on hand, without a word, and only 1 came off the
 * stock. After a save, the parts it uses beyond what the stock has (On hand, plus what this repair
 * order has already taken) are named, so purchasing sees the shortfall. The save stands: the part
 * may be on its way.
 */
final class RepairOrderPartShortfall
{
    public function __construct(
        private readonly PartSearch $parts,
        private readonly RepairOrderStockIssue $stockIssue,
    ) {
    }

    /** @return list<string> e.g. "Brake Pad (QACH-1001): 3 on this repair order, 1 in stock" */
    public function of(RepairOrder $repairOrder): array
    {
        /** @var array<int, array{product: ProductCore, quantity: string}> $wanted */
        $wanted = [];
        foreach ($repairOrder->getJobs() as $job) {
            foreach ($job->getLines() as $line) {
                $product = $line->getProduct();
                if ($line->getType() === ServiceLineType::Part && $product !== null && $product->getId() !== null) {
                    $wanted[$product->getId()] = ['product' => $product, 'quantity' => QuantityScale::add($wanted[$product->getId()]['quantity'] ?? '0', QuantityScale::canonical($line->getQuantity()))];
                }
            }
        }
        if ($wanted === []) {
            return [];
        }

        $stock = $this->parts->stock(array_values(array_column($wanted, 'product')));
        $issued = $this->stockIssue->issuedFor($repairOrder);
        $short = [];
        foreach ($wanted as $id => $item) {
            $have = (float) ($stock[$id][0] ?? 0.0) + (float) ($issued[$id] ?? 0);
            if ((float) $item['quantity'] > $have + 0.0001) {
                $short[] = sprintf('%s: %s on this repair order, %s in stock', ItemLabel::product($item['product']), self::plain((float) $item['quantity']), self::plain(max(0.0, $have)));
            }
        }

        return $short;
    }

    private static function plain(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.') ?: '0';
    }
}
