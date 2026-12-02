<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Observer;

use Eighteentec\Freegift\Model\Config;
use Eighteentec\Freegift\Model\GiftItemPrice;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;

/**
 * Keeps the claimed gift lines at zero on every totals collection, in every area.
 *
 * The zero is already persisted on the quote item by {@see GiftItemPrice::persist()};
 * this re-asserts it in memory before the collectors run, so a qty update, a coupon
 * re-collect or the admin "Manage Shopping Cart" page cannot put the gift back to full price.
 *
 * `claimFromSession` is switched on for the storefront only (etc/frontend/di.xml): that is
 * the one area with the shopper's checkout session, where newly claimed lines get flagged.
 */
class ApplyGiftItemPrice implements ObserverInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly GiftItemPrice $giftItemPrice,
        private readonly bool $claimFromSession = false
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $quote = $observer->getEvent()->getData('quote');

        if (!$quote instanceof Quote || !$quote->getId()) {
            return;
        }

        if (!$this->config->shouldZeroGiftPrice((int) $quote->getStoreId())) {
            return;
        }

        $this->giftItemPrice->apply($quote, $this->claimFromSession);
    }
}
