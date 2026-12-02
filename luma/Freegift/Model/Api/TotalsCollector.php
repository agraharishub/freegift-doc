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
use Eighteentec\Freegift\Model\SelectedGiftStorage;

/**
 * Calls the `totals-collector-url` App Builder action and normalises its answer.
 *
 * Request:
 *  {
 *    "cartId": "z5ng4DUrlCL9A9MztLayVXqZTxmbiDiR",
 *    "customertoken": "",
 *    "customerGroup": 0,
 *    "store": "default",
 *    "selectedFreeGift": {},
 *    "debug": false
 *  }
 */
class TotalsCollector
{
    public function __construct(
        private readonly Client $client,
        private readonly Config $config,
        private readonly CartContext $cartContext,
        private readonly CustomerToken $customerToken,
        private readonly SelectedGiftStorage $selectedGiftStorage
    ) {
    }

    /**
     * @return array<string, mixed> normalised gift state
     * @throws ApiException
     */
    public function execute(): array
    {
        $storeId = $this->cartContext->getStoreId();
        $quoteId = $this->cartContext->getQuoteId();
        $cartId = $this->cartContext->getMaskedCartId();

        if ($cartId === '') {
            throw new ApiException(__('There is no active cart to check for free gifts.'));
        }

        $payload = [
            'cartId' => $cartId,
            'customertoken' => $this->customerToken->get($storeId),
            'customerGroup' => $this->cartContext->getCustomerGroupId(),
            'store' => $this->cartContext->getStoreCode(),
            // Always empty, serialised as {} rather than []. The collector counts the
            // selection on top of the gift lines already in the cart, and validate-add puts
            // a claimed gift straight into the cart, so sending the claims again would count
            // each gift twice and report the offer as used up after the first one.
            'selectedFreeGift' => new \stdClass(),
            'debug' => $this->config->isDebugEnabled($storeId),
        ];

        $response = $this->client->post($this->config->getTotalsCollectorUrl($storeId), $payload, $storeId);

        $removedGifts = $this->toList($response['removedGifts'] ?? []);
        if ($removedGifts !== []) {
            $this->selectedGiftStorage->pruneRemoved($quoteId, $removedGifts);
        }

        return $this->normalize($response, $removedGifts);
    }

    /**
     * @param array<string, mixed> $response
     * @param array<int, mixed> $removedGifts
     * @return array<string, mixed>
     */
    private function normalize(array $response, array $removedGifts): array
    {
        $gifts = [];
        foreach ($this->toList($response['gifts'] ?? []) as $gift) {
            if (!is_array($gift) || ($gift['sku'] ?? '') === '') {
                continue;
            }

            $gifts[] = [
                'sku' => (string) $gift['sku'],
                'name' => (string) ($gift['name'] ?? $gift['sku']),
                'uid' => (string) ($gift['uid'] ?? ''),
                'optionId' => isset($gift['optionId']) ? (int) $gift['optionId'] : null,
                'claimedQty' => (int) ($gift['claimedQty'] ?? 0),
            ];
        }

        $remainingQty = (int) ($response['remainingQty'] ?? 0);
        $eligible = (bool) ($response['eligible'] ?? false);
        $success = (bool) ($response['success'] ?? false);
        $enabled = (bool) ($response['enabled'] ?? false);

        return [
            'success' => $success,
            'enabled' => $enabled,
            // success, enabled, eligible and at least one gift carrying a SKU must all hold,
            // and there has to be something left to claim.
            'eligible' => $success && $enabled && $eligible && $remainingQty > 0 && $gifts !== [],
            'rawEligible' => $eligible,
            'ruleId' => isset($response['ruleId']) ? (string) $response['ruleId'] : null,
            'ruleName' => isset($response['ruleName']) ? (string) $response['ruleName'] : null,
            'claimedQty' => (int) ($response['claimedQty'] ?? 0),
            'remainingQty' => $remainingQty,
            'gifts' => $gifts,
            'removedGifts' => $removedGifts,
        ];
    }

    /**
     * @param mixed $value
     * @return array<int, mixed>
     */
    private function toList($value): array
    {
        return is_array($value) ? array_values($value) : [];
    }
}
