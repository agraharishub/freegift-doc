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
 */
class GiftItemMarker
{
    public const OPTION_CODE = 'eighteentec_freegift';

    /**
     * Prefix of the decoded `uid` App Builder reports for the gift's "free variant" custom option.
     */
    private const CUSTOM_OPTION_UID_PREFIX = 'custom-option/';

    public function isMarked(QuoteItem $item): bool
    {
        return $item->getOptionByCode(self::OPTION_CODE) !== null;
    }

    /**
     * @return bool true when the flag was newly added
     */
    public function mark(QuoteItem $item, string $ruleId): bool
    {
        if ($this->isMarked($item)) {
            return false;
        }

        $item->addOption([
            'code' => self::OPTION_CODE,
            'value' => $ruleId !== '' ? $ruleId : '1',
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
