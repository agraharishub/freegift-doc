<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Model;

use Eighteentec\Freegift\Logger\Logger;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\Quote\Item as QuoteItem;

/**
 * Prices the claimed gift lines at zero.
 *
 * This is the in-process counterpart of the out-of-process totals collector's
 * `item_prices` modification (see etc/webhooks.xml). Either one can be switched off with
 * the "Zero the Gift Line Price" setting, so they never fight over the same line.
 *
 * A gift line is identified by the item id validate-add returns - never by SKU, as the
 * same product can also sit in the cart as a normal paid line. That item is flagged with
 * {@see GiftItemMarker}, which is stored on the quote item itself, so the zero holds in
 * every area: the storefront, the admin "Manage Shopping Cart" page, REST and GraphQL.
 *
 * The zero is written to `quote_item.custom_price` / `original_custom_price`, which the
 * totals collectors honour and which carry over to the order item.
 */
class GiftItemPrice
{
    public function __construct(
        private readonly QuoteFactory $quoteFactory,
        private readonly CartRepositoryInterface $quoteRepository,
        private readonly GiftItemMarker $giftItemMarker,
        private readonly SelectedGiftStorage $selectedGiftStorage,
        private readonly CartContext $cartContext,
        private readonly Config $config,
        private readonly Logger $logger
    ) {
    }

    /**
     * Zeroes every flagged gift line of an in-memory quote. Safe to call on every totals collection.
     *
     * @param bool $claimFromSession also flag the lines the current shopper claimed in this
     *                               session - storefront only, other areas have no such session
     * @return bool true when a line was newly flagged or was not already at zero
     */
    public function apply(Quote $quote, bool $claimFromSession = false): bool
    {
        if (!$quote->getId()) {
            return false;
        }

        $changed = $claimFromSession && $this->flagSessionClaims($quote);

        foreach ($quote->getAllVisibleItems() as $item) {
            if ($item instanceof QuoteItem && $this->giftItemMarker->isMarked($item)) {
                $changed = $this->zero($item) || $changed;
            }
        }

        return $changed;
    }

    /**
     * Loads the current quote fresh, flags and zeroes the gift lines, and saves it.
     *
     * Called straight after validate-add. App Builder created the line out of band, so
     * neither the session quote nor the repository's cached instance (loaded earlier in
     * this request) contains it - reading either would find nothing to price and save nothing.
     *
     * @return bool true when the quote was re-saved
     */
    public function persist(): bool
    {
        $quoteId = $this->cartContext->getQuoteId();

        if ($quoteId === 0 || !$this->config->shouldZeroGiftPrice($this->cartContext->getStoreId())) {
            return false;
        }

        try {
            $quote = $this->quoteFactory->create()->loadByIdWithoutStore($quoteId);
        } catch (\Exception $e) {
            $this->logger->error('Unable to reload the quote to zero the free gift: ' . $e->getMessage());

            return false;
        }

        if (!$quote->getId()) {
            return false;
        }

        $this->forgetMissingItems($quote);

        if (!$this->apply($quote, true)) {
            return false;
        }

        try {
            $quote->setTotalsCollectedFlag(false)->collectTotals();
            $this->quoteRepository->save($quote);
        } catch (\Exception $e) {
            $this->logger->error('Unable to save the zeroed free gift line: ' . $e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Flags the lines this session claimed.
     *
     * Primarily the item ids validate-add reported. If App Builder later re-creates the gift
     * line under a new id, it is found again by the gift's "free variant" custom option on
     * the claimed SKU - a paid line of the same product does not carry that option.
     *
     * @return bool true when a line was newly flagged
     */
    private function flagSessionClaims(Quote $quote): bool
    {
        $quoteId = (int) $quote->getId();
        $ruleId = $this->selectedGiftStorage->getRuleId($quoteId);
        $flagged = false;

        foreach ($this->selectedGiftStorage->getItemIds($quoteId) as $itemId) {
            $item = $quote->getItemById($itemId);

            if ($item instanceof QuoteItem && !$item->getParentItem()) {
                $flagged = $this->giftItemMarker->mark($item, $ruleId) || $flagged;
            }
        }

        $optionIds = $this->selectedGiftStorage->getOptionIds($quoteId);
        if ($optionIds === []) {
            return $flagged;
        }

        foreach ($quote->getAllVisibleItems() as $item) {
            if (!$item instanceof QuoteItem || $this->giftItemMarker->isMarked($item)) {
                continue;
            }

            $giftOptionIds = $optionIds[(string) $item->getSku()] ?? [];

            if ($giftOptionIds !== []
                && array_intersect($giftOptionIds, $this->giftItemMarker->getCustomOptionIds($item)) !== []
            ) {
                $flagged = $this->giftItemMarker->mark($item, $ruleId) || $flagged;
            }
        }

        return $flagged;
    }

    /**
     * Drops ids whose line is gone, e.g. the customer removed the gift from the cart.
     *
     * Only safe against a freshly loaded quote.
     */
    private function forgetMissingItems(Quote $quote): void
    {
        $quoteId = (int) $quote->getId();
        $missing = [];

        foreach ($this->selectedGiftStorage->getItemIds($quoteId) as $itemId) {
            if (!$quote->getItemById($itemId) instanceof QuoteItem) {
                $missing[] = $itemId;
            }
        }

        $this->selectedGiftStorage->forgetItems($quoteId, $missing);
    }

    /**
     * @return bool true when the line was not already priced at zero
     */
    private function zero(QuoteItem $item): bool
    {
        $changed = false;

        foreach ($this->getLines($item) as $line) {
            if (!$this->isZeroed($line)) {
                $changed = true;
            }

            $product = $line->getProduct();
            if ($product !== null) {
                // Custom prices are only honoured when the product skips price re-validation.
                $product->setIsSuperMode(true);
            }

            $line->setCustomPrice(0.0);
            $line->setOriginalCustomPrice(0.0);

            // getCalculationPrice() memoises, so drop the cached value before the
            // collectors read it back.
            $line->unsetData('calculation_price');
            $line->unsetData('base_calculation_price');
        }

        return $changed;
    }

    private function isZeroed(QuoteItem $line): bool
    {
        return $line->hasCustomPrice() && (float) $line->getCustomPrice() === 0.0
            && $line->hasOriginalCustomPrice() && (float) $line->getOriginalCustomPrice() === 0.0;
    }

    /**
     * The gift line plus, for composite products, the children that carry the price.
     *
     * @return QuoteItem[]
     */
    private function getLines(QuoteItem $item): array
    {
        $lines = [$item];

        foreach ($item->getChildren() as $child) {
            if ($child instanceof QuoteItem) {
                $lines[] = $child;
            }
        }

        return $lines;
    }
}
