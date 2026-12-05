<?php

declare(strict_types=1);

namespace App\Maxeme\Listing;

use App\Entity\ProductCore;
use App\Entity\ProductInventory;
use App\Entity\Warehouse;
use InventoryDepthBundle\Entity\InventoryDetail;
use App\Maxeme\Accounting\Money;
use App\Service\Product\ProductPicker;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The part search of the invoice's and the repair order / service line pickers: core's product
 * search (name, SKU, barcode), Active products only (ProductCore::isSellable(); not Draft or
 * Inactive), each priced at its Sale Price, else its Original Price, with its stock (QA #28: the
 * writer could not see that a part is out of stock): "On hand 2 · Available 1", over all warehouses,
 * counted as the product's stock page counts them.
 */
final class PartSearch
{
    public function __construct(
        private readonly ProductPicker $products,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return list<array{label: string, value: int|null, price: string|null, stock: string}> */
    public function search(string $term): array
    {
        $found = array_values(array_filter($this->products->searchPage($term)['products'], static fn (ProductCore $product): bool => $product->isSellable()));
        $stock = $this->stock($found);
        $items = [];
        foreach ($found as $product) {
            [$onHand, $available] = $stock[$product->getId()] ?? [0.0, 0.0];
            $items[] = [
                'label' => ItemLabel::product($product),
                'value' => $product->getId(),
                'price' => self::price($product),
                'stock' => sprintf('On hand %s · Available %s', self::quantity($onHand), self::quantity($available)),
            ];
        }

        return $items;
    }

    /**
     * On hand (quantity + received − sold, as the stock page counts it: QA #24) and available, per
     * product id, over all warehouses.
     *
     * @param list<ProductCore> $products
     *
     * @return array<int, array{0: float, 1: float}>
     */
    private function stock(array $products): array
    {
        if ($products === []) {
            return [];
        }
        $stock = [];
        foreach ($this->entityManager->getRepository(ProductInventory::class)->findBy(['product' => $products]) as $inventory) {
            $id = (int) $inventory->getProduct()->getId();
            $stock[$id] ??= [0.0, 0.0];
            $warehouse = $inventory->getWarehouse();
            $sold = $warehouse instanceof Warehouse ? (float) $this->entityManager->getRepository(InventoryDetail::class)->soldTotal($inventory->getProduct(), $warehouse) : 0.0;
            $stock[$id][0] += (float) $inventory->getQuantity() + (float) $inventory->getReceivedQuantity() - $sold;
            $stock[$id][1] += (float) $inventory->getAvailableQuantity();
        }

        return $stock;
    }

    private static function quantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.') ?: '0';
    }

    /** What a part is charged at: its Sale Price, else its Original Price. */
    public static function price(ProductCore $product): ?string
    {
        return Money::rounded($product->getDefaultPrice() ?? $product->getOriginalPrice());
    }
}
