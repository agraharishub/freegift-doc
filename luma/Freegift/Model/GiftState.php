<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Model;

/**
 * Builds the payload the storefront popup consumes.
 *
 * `stateKey` fingerprints the current offer so the popup can auto-open once per
 * cart state instead of on every page view.
 */
class GiftState
{
    public function __construct(
        private readonly CartContext $cartContext
    ) {
    }

    /**
     * @param array<string, mixed> $state normalised totals-collector response
     * @return array<string, mixed>
     */
    public function fromResponse(array $state): array
    {
        return [
            // The collector's own switch, not the module setting - a disabled offer must
            // not open the popup even when the module is on.
            'enabled' => (bool) ($state['enabled'] ?? false),
            'success' => (bool) ($state['success'] ?? false),
            'eligible' => (bool) ($state['eligible'] ?? false),
            'ruleId' => $state['ruleId'] ?? null,
            'ruleName' => $state['ruleName'] ?? null,
            'claimedQty' => (int) ($state['claimedQty'] ?? 0),
            'remainingQty' => (int) ($state['remainingQty'] ?? 0),
            'gifts' => $state['gifts'] ?? [],
            // Non-empty when the collector pulled a gift back out of the cart, e.g. the
            // customer dropped below the qualifying quantity. The storefront refreshes
            // its cart sections so the removal is visible straight away.
            'removedGifts' => $state['removedGifts'] ?? [],
            'stateKey' => $this->buildStateKey($state),
            'error' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function disabled(): array
    {
        return $this->emptyState() + ['enabled' => false];
    }

    /**
     * @return array<string, mixed>
     */
    public function notEligible(): array
    {
        return $this->emptyState() + ['enabled' => true];
    }

    /**
     * @return array<string, mixed>
     */
    public function failed(string $message): array
    {
        return ['error' => $message] + $this->emptyState() + ['enabled' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyState(): array
    {
        return [
            'success' => false,
            'eligible' => false,
            'ruleId' => null,
            'ruleName' => null,
            'claimedQty' => 0,
            'remainingQty' => 0,
            'gifts' => [],
            'removedGifts' => [],
            'stateKey' => '',
            'error' => null,
        ];
    }

    /**
     * @param array<string, mixed> $state
     */
    private function buildStateKey(array $state): string
    {
        if (!($state['eligible'] ?? false)) {
            return '';
        }

        $skus = [];
        foreach ($state['gifts'] ?? [] as $gift) {
            $skus[] = (string) ($gift['sku'] ?? '');
        }
        sort($skus);

        return md5(implode('|', [
            $this->cartContext->getQuoteId(),
            (string) ($state['ruleId'] ?? ''),
            (int) ($state['claimedQty'] ?? 0),
            (int) ($state['remainingQty'] ?? 0),
            implode(',', $skus),
        ]));
    }
}
