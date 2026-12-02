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
 * Two things are kept, both scoped to a quote id so a new cart always starts clean:
 *
 *  * `gifts` - the sku => qty map that feeds the `selectedFreeGift` node of the
 *    totals-collector payload: empty ({}) until the first gift is claimed, then
 *    {"BB13": 1}.
 *  * `items` - the quote item ids that validate-add reported, as itemId => sku.
 *    {@see GiftItemPrice} flags exactly these lines as gifts and zeroes them.
 *  * `options` - sku => the "free variant" custom option ids of the claimed gift, used to
 *    find the line again if App Builder re-creates it under a new item id.
 *  * `rule_id` - the rule the gift was claimed under.
 *
 * Entries reported back in `removedGifts` are pruned from both maps.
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
     * Quote item ids of the gift lines claimed for this cart.
     *
     * @return int[]
     */
    public function getItemIds(int $quoteId): array
    {
        return array_map('intval', array_keys($this->readItems($quoteId)));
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
     * @param int[] $itemIds quote item ids reported by validate-add
     * @param int[] $optionIds free variant custom option ids reported by validate-add
     */
    public function add(
        int $quoteId,
        string $sku,
        int $qty = 1,
        array $itemIds = [],
        array $optionIds = [],
        string $ruleId = ''
    ): void {
        if ($sku === '' || $qty < 1) {
            return;
        }

        $gifts = $this->get($quoteId);
        $gifts[$sku] = ($gifts[$sku] ?? 0) + $qty;

        $items = $this->readItems($quoteId);
        foreach ($itemIds as $itemId) {
            if ((int) $itemId > 0) {
                $items[(int) $itemId] = $sku;
            }
        }

        $options = $this->getOptionIds($quoteId);
        $options[$sku] = array_values(array_unique(array_merge(
            $options[$sku] ?? [],
            array_filter(array_map('intval', $optionIds))
        )));

        $this->save($quoteId, $gifts, $items, $options, $ruleId !== '' ? $ruleId : $this->getRuleId($quoteId));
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

        if ($gifts === [] && $items === []) {
            return;
        }

        foreach ($removedGifts as $removed) {
            $sku = is_array($removed) ? (string) ($removed['sku'] ?? '') : (string) $removed;

            if ($sku === '') {
                continue;
            }

            unset($gifts[$sku], $options[$sku]);
            $items = array_filter($items, static fn ($itemSku): bool => $itemSku !== $sku);
        }

        $this->save($quoteId, $gifts, $items, $options, $this->getRuleId($quoteId));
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

        $this->save($quoteId, $this->get($quoteId), $items, $this->getOptionIds($quoteId), $this->getRuleId($quoteId));
    }

    public function reset(): void
    {
        $this->checkoutSession->unsetData(self::SESSION_KEY);
    }

    /**
     * @return array<int, string> itemId => sku
     */
    private function readItems(int $quoteId): array
    {
        $items = $this->read($quoteId)['items'] ?? [];

        return is_array($items) ? $items : [];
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
     * @param array<int, string> $items
     * @param array<string, int[]> $options
     */
    private function save(int $quoteId, array $gifts, array $items, array $options, string $ruleId): void
    {
        $this->checkoutSession->setData(
            self::SESSION_KEY,
            ['quote_id' => $quoteId, 'gifts' => $gifts, 'items' => $items, 'options' => $options, 'rule_id' => $ruleId]
        );
    }
}
