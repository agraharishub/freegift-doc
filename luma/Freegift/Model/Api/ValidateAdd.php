<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Model\Api;

use Eighteentec\Freegift\Exception\ApiException;
use Eighteentec\Freegift\Model\CartContext;
use Eighteentec\Freegift\Model\Config;
use Eighteentec\Freegift\Model\CustomerToken;
use Eighteentec\Freegift\Model\GiftItemMarker;
use Eighteentec\Freegift\Model\SelectedGiftStorage;

/**
 * Calls the `validate-add-url` App Builder action, which validates the chosen gift
 * and puts the corresponding custom-option line item into the cart.
 *
 * Request:
 *  {
 *    "selectedSku": "BB13",
 *    "ruleId": "bf873769-3e7b-4ec9-9426-d3c95c2e2cb4",
 *    "cartId": "z5ng4DUrlCL9A9MztLayVXqZTxmbiDiR",
 *    "customertoken": "",
 *    "store": "default"
 *  }
 */
class ValidateAdd
{
    public function __construct(
        private readonly Client $client,
        private readonly Config $config,
        private readonly CartContext $cartContext,
        private readonly CustomerToken $customerToken,
        private readonly SelectedGiftStorage $selectedGiftStorage,
        private readonly GiftItemMarker $giftItemMarker
    ) {
    }

    /**
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function execute(string $selectedSku, string $ruleId): array
    {
        if ($selectedSku === '') {
            throw new ApiException(__('Please choose a free gift.'));
        }

        $storeId = $this->cartContext->getStoreId();
        $quoteId = $this->cartContext->getQuoteId();
        $cartId = $this->cartContext->getMaskedCartId();

        if ($cartId === '') {
            throw new ApiException(__('There is no active cart to add the free gift to.'));
        }

        $payload = [
            'selectedSku' => $selectedSku,
            'ruleId' => $ruleId,
            'cartId' => $cartId,
            'customertoken' => $this->customerToken->get($storeId),
            'store' => $this->cartContext->getStoreCode(),
        ];

        $response = $this->client->post($this->config->getValidateAddUrl($storeId), $payload, $storeId);

        $items = is_array($response['items'] ?? null) ? array_values($response['items']) : [];

        // The gift counts as claimed only when the envelope *and* every reported line
        // succeeded. A partial add must not be presented to the customer as a success.
        $success = (bool) ($response['success'] ?? false)
            && $items !== []
            && $this->allItemsSucceeded($items);

        if ($success) {
            $this->selectedGiftStorage->add(
                $quoteId,
                $selectedSku,
                $this->getAddedQty($items, $selectedSku),
                $this->getItemQtys($items),
                $this->getOptionIds($items),
                (string) ($response['ruleId'] ?? $ruleId),
                is_array($response['conditions'] ?? null) ? $response['conditions'] : []
            );
        }

        return [
            'success' => $success,
            'message' => $this->getMessage($response, $items, $success),
            'sku' => (string) ($response['sku'] ?? $selectedSku),
            'ruleId' => (string) ($response['ruleId'] ?? $ruleId),
            'cartId' => (string) ($response['cartId'] ?? $cartId),
            'items' => $items,
            // Partial success: the gift is in the cart, but App Builder could not record it,
            // so its item-prices webhook will not price the line at zero.
            'warning' => $success ? trim((string) ($response['warning'] ?? '')) : '',
        ];
    }

    /**
     * @param array<int, mixed> $items
     */
    private function allItemsSucceeded(array $items): bool
    {
        foreach ($items as $item) {
            if (!is_array($item) || !($item['success'] ?? false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The lines that were added - these are the lines to price at zero - and the units
     * granted on each.
     *
     * @param array<int, mixed> $items
     * @return array<int, int> quote item id => qty
     */
    private function getItemQtys(array $items): array
    {
        $itemQtys = [];

        foreach ($items as $item) {
            $itemId = is_array($item) ? (int) ($item['itemId'] ?? 0) : 0;

            if ($itemId > 0) {
                $itemQtys[$itemId] = ($itemQtys[$itemId] ?? 0) + max(1, (int) ($item['quantity'] ?? 1));
            }
        }

        return $itemQtys;
    }

    /**
     * The gift's "free variant" custom option ids, decoded from items[].uid.
     *
     * @param array<int, mixed> $items
     * @return int[]
     */
    private function getOptionIds(array $items): array
    {
        $optionIds = [];

        foreach ($items as $item) {
            $optionId = is_array($item) ? $this->giftItemMarker->decodeCustomOptionUid((string) ($item['uid'] ?? '')) : 0;

            if ($optionId > 0) {
                $optionIds[] = $optionId;
            }
        }

        return $optionIds;
    }

    /**
     * On failure prefer the message of the line that failed - it is the specific one.
     *
     * @param array<string, mixed> $response
     * @param array<int, mixed> $items
     */
    private function getMessage(array $response, array $items, bool $success): string
    {
        if (!$success) {
            foreach ($items as $item) {
                if (is_array($item) && !($item['success'] ?? false) && ($item['message'] ?? '') !== '') {
                    return (string) $item['message'];
                }
            }
        }

        return (string) ($response['message'] ?? '');
    }

    /**
     * Quantity actually added, falling back to 1 when the response does not itemise it.
     *
     * @param array<int, mixed> $items
     */
    private function getAddedQty(array $items, string $selectedSku): int
    {
        $qty = 0;

        foreach ($items as $item) {
            if (!is_array($item) || !($item['success'] ?? true)) {
                continue;
            }

            if ((string) ($item['sku'] ?? '') === $selectedSku) {
                $qty += (int) ($item['quantity'] ?? 1);
            }
        }

        return $qty > 0 ? $qty : 1;
    }
}
