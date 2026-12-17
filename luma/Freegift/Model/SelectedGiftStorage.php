<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Model;

use Magento\Checkout\Model\Session as CheckoutSession;

/**
 * Tracks which gifts the customer has already claimed for the current cart.
 *
 * Everything kept here is scoped to a quote id so a new cart always starts clean:
 *
 *  * `gifts` - the sku => qty map that feeds the `selectedFreeGift` node of the
 *    totals-collector payload: empty ({}) until the first gift is claimed, then
 *    {"BB13": 1}.
 *  * `items` - the quote item ids that validate-add reported, as
 *    itemId => ['sku' => sku, 'qty' => units granted on that line].
 *    {@see GiftItemPrice} flags exactly these lines as gifts and zeroes them.
 *  * `unassigned` - sku => units granted without a reported item id.
 *  * `options` - sku => the "free variant" custom option ids of the claimed gift, used to
 *    find the line again if App Builder re-creates it under a new item id.
 *  * `rule_id` - the rule the gift was claimed under.
 *  * `conditions` - what the cart must hold to keep that rule's gifts, see {@see GiftEntitlement}.
 *
 * Entries reported back in `removedGifts` are pruned from all of them.
 */
class SelectedGiftStorage
{
    private const SESSION_KEY = 'eighteentec_freegift_selected';

    public function __construct(
        private readonly CheckoutSession $checkoutSession
    ) {
    }

    /**
     * @return array<string, int> sku => qty
     */
    public function get(int $quoteId): array
    {
        $gifts = $this->read($quoteId)['gifts'] ?? [];

        return is_array($gifts) ? $gifts : [];
    }

    /**
     * The gift lines claimed for this cart, with the units granted on each.
     *
     * @return array<int, array{sku: string, qty: int}> itemId => grant
     */
    public function getItemGrants(int $quoteId): array
    {
        return $this->readItems($quoteId);
    }

    /**
     * Units granted without a reported line.
     *
     * @return array<string, int> sku => qty
     */
    public function getUnassigned(int $quoteId): array
    {
        $unassigned = $this->read($quoteId)['unassigned'] ?? [];

        return is_array($unassigned) ? $unassigned : [];
    }

    /**
     * Free variant custom option ids per claimed sku.
     *
     * @return array<string, int[]>
     */
    public function getOptionIds(int $quoteId): array
    {
        $options = $this->read($quoteId)['options'] ?? [];

        return is_array($options) ? $options : [];
    }

    public function getRuleId(int $quoteId): string
    {
        return (string) ($this->read($quoteId)['rule_id'] ?? '');
    }

    /**
     * @return array<string, mixed> empty when App Builder reported none
     */
    public function getConditions(int $quoteId): array
    {
        $conditions = $this->read($quoteId)['conditions'] ?? [];

        return is_array($conditions) ? $conditions : [];
    }

    /**
     * @param array<int, int> $itemQtys units added per quote item id reported by validate-add
     * @param int[] $optionIds free variant custom option ids reported by validate-add
     * @param array<string, mixed> $conditions what the cart must hold to keep the gift
     */
    public function add(
        int $quoteId,
        string $sku,
        int $qty = 1,
        array $itemQtys = [],
        array $optionIds = [],
        string $ruleId = '',
        array $conditions = []
    ): void {
        if ($sku === '' || $qty < 1) {
            return;
        }

        $gifts = $this->get($quoteId);
        $gifts[$sku] = ($gifts[$sku] ?? 0) + $qty;

        $items = $this->readItems($quoteId);
        $reportedQty = 0;
        foreach ($itemQtys as $itemId => $itemQty) {
            // A repeated claim can land on the same line, so its grant adds up.
            $items[$itemId] = ['sku' => $sku, 'qty' => ($items[$itemId]['qty'] ?? 0) + $itemQty];
            $reportedQty += $itemQty;
        }

        $unassigned = $this->getUnassigned($quoteId);
        if ($qty > $reportedQty) {
            $unassigned[$sku] = ($unassigned[$sku] ?? 0) + $qty - $reportedQty;
        }

        $options = $this->getOptionIds($quoteId);
        $options[$sku] = array_values(array_unique(array_merge(
            $options[$sku] ?? [],
            array_filter(array_map('intval', $optionIds))
        )));

        $this->save(
            $quoteId,
            $gifts,
            $items,
            $options,
            $ruleId !== '' ? $ruleId : $this->getRuleId($quoteId),
            $unassigned,
            $conditions
        );
    }

    /**
     * Moves granted units onto a line found under a new item id, so they cannot be used twice.
     *
     * @param int[] $lostItemIds lines of the same sku that are gone and give up their units
     */
    public function reassign(int $quoteId, string $sku, int $itemId, int $qty, array $lostItemIds): void
    {
        $items = $this->readItems($quoteId);
        $unassigned = $this->getUnassigned($quoteId);

        $items[$itemId] = ['sku' => $sku, 'qty' => $qty];

        $taken = min($qty, $unassigned[$sku] ?? 0);
        $unassigned[$sku] = ($unassigned[$sku] ?? 0) - $taken;
        $qty -= $taken;

        foreach ($lostItemIds as $lostItemId) {
            $taken = min($qty, $items[$lostItemId]['qty'] ?? 0);
            if ($taken < 1) {
                continue;
            }

            $qty -= $taken;
            $items[$lostItemId]['qty'] -= $taken;
            if ($items[$lostItemId]['qty'] < 1) {
                unset($items[$lostItemId]);
            }
        }

        $this->save(
            $quoteId,
            $this->get($quoteId),
            $items,
            $this->getOptionIds($quoteId),
            $this->getRuleId($quoteId),
            array_filter($unassigned)
        );
    }

    /**
     * Drops gifts the totals collector reported as removed, along with their line items.
     *
     * @param array<int, mixed> $removedGifts entries from the `removedGifts` response node
     */
    public function pruneRemoved(int $quoteId, array $removedGifts): void
    {
        if ($removedGifts === []) {
            return;
        }

        $gifts = $this->get($quoteId);
        $items = $this->readItems($quoteId);
        $options = $this->getOptionIds($quoteId);
        $unassigned = $this->getUnassigned($quoteId);

        if ($gifts === [] && $items === []) {
            return;
        }

        foreach ($removedGifts as $removed) {
            $sku = is_array($removed) ? (string) ($removed['sku'] ?? '') : (string) $removed;

            if ($sku === '') {
                continue;
            }

            unset($gifts[$sku], $options[$sku], $unassigned[$sku]);
            $items = array_filter($items, static fn (array $grant): bool => $grant['sku'] !== $sku);
        }

        $this->save($quoteId, $gifts, $items, $options, $this->getRuleId($quoteId), $unassigned);
    }

    /**
     * Forgets line items that are no longer in the quote, e.g. the customer deleted the gift.
     *
     * @param int[] $itemIds
     */
    public function forgetItems(int $quoteId, array $itemIds): void
    {
        if ($itemIds === []) {
            return;
        }

        $items = $this->readItems($quoteId);
        if ($items === []) {
            return;
        }

        foreach ($itemIds as $itemId) {
            unset($items[(int) $itemId]);
        }

        $this->save(
            $quoteId,
            $this->get($quoteId),
            $items,
            $this->getOptionIds($quoteId),
            $this->getRuleId($quoteId),
            $this->getUnassigned($quoteId)
        );
    }

    public function reset(): void
    {
        $this->checkoutSession->unsetData(self::SESSION_KEY);
    }

    /**
     * @return array<int, array{sku: string, qty: int}> itemId => grant
     */
    private function readItems(int $quoteId): array
    {
        $items = $this->read($quoteId)['items'] ?? [];

        if (!is_array($items)) {
            return [];
        }

        // Sessions started before the quantity was recorded hold itemId => sku, one unit each.
        return array_map(
            static fn ($grant): array => is_array($grant) ? $grant : ['sku' => (string) $grant, 'qty' => 1],
            $items
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function read(int $quoteId): array
    {
        $data = $this->checkoutSession->getData(self::SESSION_KEY);

        if (!is_array($data) || (int) ($data['quote_id'] ?? 0) !== $quoteId) {
            return [];
        }

        return $data;
    }

    /**
     * @param array<string, int> $gifts
     * @param array<int, array{sku: string, qty: int}> $items
     * @param array<string, int[]> $options
     * @param array<string, int> $unassigned
     * @param array<string, mixed>|null $conditions null keeps the stored ones
     */
    private function save(
        int $quoteId,
        array $gifts,
        array $items,
        array $options,
        string $ruleId,
        array $unassigned,
        ?array $conditions = null
    ): void {
        $conditions ??= $this->getConditions($quoteId);

        $this->checkoutSession->setData(self::SESSION_KEY, [
            'quote_id' => $quoteId,
            'gifts' => $gifts,
            'items' => $items,
            'options' => $options,
            'rule_id' => $ruleId,
            'unassigned' => $unassigned,
            'conditions' => $conditions,
        ]);
    }
}
