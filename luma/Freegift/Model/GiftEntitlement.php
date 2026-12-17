<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Model;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item as QuoteItem;

/**
 * How many gift units a cart earns under the conditions recorded with the gift.
 *
 * App Builder takes unearned gifts out of the cart, but only when the storefront asks it
 * to. This is the same check on Commerce's own data, so a shopper who removes the paid
 * items through REST or GraphQL does not keep the gift for free. It mirrors the app's
 * price webhook (freegift-webhook/entitlement.js) - keep the two in step.
 */
class GiftEntitlement
{
    public function __construct(
        private readonly GiftItemMarker $giftItemMarker
    ) {
    }

    /**
     * @param array<string, mixed> $conditions
     */
    public function getEarnedQty(Quote $quote, array $conditions): int
    {
        $paidQty = 0.0;
        $subtotal = 0.0;

        foreach ($quote->getAllVisibleItems() as $item) {
            if (!$item instanceof QuoteItem || $this->giftItemMarker->isMarked($item)) {
                continue;
            }

            $paidQty += (float) $item->getQty() * $this->getUnits($item);

            // A line added in this request has no price until totals are collected, which
            // happens after this check; the amount is then left for the next collection.
            if ($subtotal !== null) {
                $subtotal = $item->getData('price') === null
                    ? null
                    : $subtotal + (float) $item->getConvertedPrice() * (float) $item->getQty();
            }
        }

        $minCartAmount = (float) ($conditions['minCartAmount'] ?? 0);
        if ($minCartAmount > 0 && $subtotal !== null && round($subtotal, 2) < $minCartAmount) {
            return 0;
        }

        return $this->getQtyFor($paidQty, $conditions);
    }

    /**
     * @param array<string, mixed> $conditions
     */
    private function getQtyFor(float $paidQty, array $conditions): int
    {
        $tiers = $conditions['tiers'] ?? [];

        if (!is_array($tiers) || $tiers === []) {
            return $paidQty >= max(1, (int) ($conditions['minQty'] ?? 1))
                ? (int) ($conditions['freeGiftQty'] ?? 1)
                : 0;
        }

        $reached = -1;
        $earned = 0;

        foreach ($tiers as $tier) {
            $minProducts = (int) ($tier['minProducts'] ?? 0);

            if ($paidQty >= $minProducts && $minProducts > $reached) {
                $reached = $minProducts;
                $earned = (int) ($tier['freeGiftQty'] ?? 0);
            }
        }

        return $earned;
    }

    /**
     * Products in one unit of the line: rules count the products in a bundle.
     */
    private function getUnits(QuoteItem $item): float
    {
        $units = 0.0;

        foreach ($item->getChildren() as $child) {
            $units += (float) $child->getQty();
        }

        return max(1.0, $units);
    }
}
