<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Model;

use Magento\Quote\Model\Quote\Item as QuoteItem;

/**
 * Flags a quote item as a claimed free gift.
 *
 * The flag is a quote item option (quote_item_option), so it lives on the exact line
 * validate-add created rather than on its SKU: a paid line of the same product never
 * carries it. Being stored with the quote, it is visible in every area - storefront,
 * admin "Manage Shopping Cart", REST and GraphQL - without the checkout session.
 *
 * The option value also records how many units were granted, and what the cart must hold to
 * keep them: {"rule": "...", "qty": 1, "line": 491, "conditions": {"minQty": 6, ...}}.
 * A line raised past that quantity, or in a cart that no longer earns it, is not free - see
 * {@see GiftItemPrice}.
 */
class GiftItemMarker
{
    public const OPTION_CODE = 'eighteentec_freegift';

    private const LEGACY_GRANTED_QTY = 1;

    /**
     * Prefix of the decoded `uid` App Builder reports for the gift's "free variant" custom option.
     */
    private const CUSTOM_OPTION_UID_PREFIX = 'custom-option/';

    public function isMarked(QuoteItem $item): bool
    {
        return $item->getOptionByCode(self::OPTION_CODE) !== null;
    }

    /**
     * Units of the line the shopper was granted for free, 0 when the line is not a gift.
     *
     * Lines flagged before the quantity was recorded hold only the rule id. The storefront
     * claims one unit at a time, so those were granted exactly one.
     */
    public function getGrantedQty(QuoteItem $item): int
    {
        if (!$this->isMarked($item)) {
            return 0;
        }

        $value = $this->getValue($item);

        return $value !== null ? max(0, (int) ($value['qty'] ?? 0)) : self::LEGACY_GRANTED_QTY;
    }

    public function getRuleId(QuoteItem $item): string
    {
        return (string) ($this->getValue($item)['rule'] ?? '');
    }

    /**
     * What the cart must hold to keep the gift; empty for lines flagged before this was recorded.
     *
     * @return array<string, mixed>
     */
    public function getConditions(QuoteItem $item): array
    {
        $conditions = $this->getValue($item)['conditions'] ?? [];

        return is_array($conditions) ? $conditions : [];
    }

    /**
     * @return array<string, mixed>|null null when the line is not flagged or holds only a rule id
     */
    private function getValue(QuoteItem $item): ?array
    {
        $option = $item->getOptionByCode(self::OPTION_CODE);
        $value = $option === null ? null : json_decode((string) $option->getValue(), true);

        return is_array($value) ? $value : null;
    }

    /**
     * Flags the line, or raises the granted quantity of a line that is already flagged.
     *
     * Safe to repeat: the granted quantity is the total for the line, never an increment.
     *
     * @param array<string, mixed> $conditions what the cart must hold to keep the gift
     * @return bool true when the flag was added or its granted quantity was raised
     */
    public function mark(QuoteItem $item, string $ruleId, int $grantedQty, array $conditions = []): bool
    {
        if ($grantedQty < 1 || $this->getGrantedQty($item) >= $grantedQty) {
            return false;
        }

        $item->addOption([
            'code' => self::OPTION_CODE,
            // `line` keeps two gift lines distinct when a guest cart is merged into a
            // customer cart; merging them would add up the quantity but not the grant.
            'value' => json_encode(
                [
                    'rule' => $ruleId,
                    'qty' => $grantedQty,
                    'line' => (int) $item->getId(),
                    'conditions' => $conditions,
                ],
                JSON_THROW_ON_ERROR
            ),
            'product_id' => (int) $item->getProductId(),
        ]);

        // Options are only written from Item::afterSave(), which is skipped for an item
        // without data changes.
        $item->setDataChanges(true);

        return true;
    }

    /**
     * Ids of the product custom options selected on the line.
     *
     * @return int[]
     */
    public function getCustomOptionIds(QuoteItem $item): array
    {
        $option = $item->getOptionByCode('option_ids');

        if ($option === null) {
            return [];
        }

        return array_values(array_filter(array_map('intval', explode(',', (string) $option->getValue()))));
    }

    /**
     * Turns a GraphQL custom option uid (base64 "custom-option/13") into the option id.
     */
    public function decodeCustomOptionUid(string $uid): int
    {
        $decoded = base64_decode($uid, true);

        if ($decoded === false || !str_starts_with($decoded, self::CUSTOM_OPTION_UID_PREFIX)) {
            return 0;
        }

        return (int) substr($decoded, strlen(self::CUSTOM_OPTION_UID_PREFIX));
    }
}
