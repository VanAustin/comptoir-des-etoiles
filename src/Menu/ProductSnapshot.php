<?php

namespace App\Menu;

use App\Entity\Product;

/**
 * Valeurs d'un article notées dans le journal d'audit (avant et après une modification).
 */
final class ProductSnapshot
{
    /** @return array<string, mixed> */
    public static function of(Product $product): array
    {
        return [
            'name' => $product->getName(),
            'icon' => $product->getIcon(),
            'category' => $product->getCategory(),
            'price_cents' => $product->getPriceCents(),
            'initial_stock' => $product->getInitialStock(),
            'purchase_unit' => $product->getPurchaseUnit(),
            'portions_per_unit' => $product->getPortionsPerUnit(),
            'kitchen' => $product->goesToKitchen(),
            'deposit' => $product->hasDeposit(),
            'participation' => $product->isParticipation(),
            'sold_alone' => $product->isSoldAlone(),
            'composition' => $product->describeComposition(),
        ];
    }
}
