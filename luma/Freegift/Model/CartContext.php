<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Model;

use Eighteentec\Freegift\Logger\Logger;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteIdMaskFactory;
use Magento\Quote\Model\ResourceModel\Quote\QuoteIdMask as QuoteIdMaskResource;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Resolves everything the App Builder endpoints need to identify the current cart.
 */
class CartContext
{
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly CustomerSession $customerSession,
        private readonly StoreManagerInterface $storeManager,
        private readonly QuoteIdMaskFactory $quoteIdMaskFactory,
        private readonly QuoteIdMaskResource $quoteIdMaskResource,
        private readonly Config $config,
        private readonly Logger $logger
    ) {
    }

    /**
     * Current quote, or null when the visitor has no cart yet.
     */
    public function getQuote(): ?Quote
    {
        try {
            $quote = $this->checkoutSession->getQuote();
        } catch (\Exception $e) {
            $this->logger->error('Unable to load the quote for the free gift check: ' . $e->getMessage());

            return null;
        }

        return $quote->getId() ? $quote : null;
    }

    public function hasItems(): bool
    {
        $quote = $this->getQuote();

        return $quote !== null && (int) $quote->getItemsCount() > 0;
    }

    /**
     * Masked (GraphQL) cart id, which is what the App Builder actions expect.
     *
     * Customer quotes do not always have a mask row, so create one on demand -
     * QuoteIdMask::beforeSave() generates the masked value.
     */
    public function getMaskedCartId(): string
    {
        $quote = $this->getQuote();
        if ($quote === null) {
            return '';
        }

        $quoteId = (int) $quote->getId();

        try {
            $quoteIdMask = $this->quoteIdMaskFactory->create();
            $this->quoteIdMaskResource->load($quoteIdMask, $quoteId, 'quote_id');

            if (!$quoteIdMask->getMaskedId()) {
                $quoteIdMask->setQuoteId($quoteId);
                $this->quoteIdMaskResource->save($quoteIdMask);
            }

            return (string) $quoteIdMask->getMaskedId();
        } catch (\Exception $e) {
            $this->logger->error('Unable to resolve the masked cart id: ' . $e->getMessage());

            return '';
        }
    }

    public function getQuoteId(): int
    {
        $quote = $this->getQuote();

        return $quote !== null ? (int) $quote->getId() : 0;
    }

    /**
     * Customer group of the cart owner. Guests fall back to 0 per the App Builder contract.
     */
    public function getCustomerGroupId(): int
    {
        $quote = $this->getQuote();
        if ($quote !== null && $quote->getCustomerGroupId() !== null) {
            return (int) $quote->getCustomerGroupId();
        }

        if ($this->customerSession->isLoggedIn()) {
            return (int) $this->customerSession->getCustomerGroupId();
        }

        return 0;
    }

    /**
     * The configured App Builder store code, else the current store view's code.
     */
    public function getStoreCode(): string
    {
        try {
            $store = $this->storeManager->getStore();
        } catch (\Exception $e) {
            return Config::FALLBACK_STORE_CODE;
        }

        $configured = $this->config->getStoreCode((int) $store->getId());

        return $configured !== '' ? $configured : (string) $store->getCode();
    }

    public function getStoreId(): ?int
    {
        try {
            return (int) $this->storeManager->getStore()->getId();
        } catch (\Exception $e) {
            return null;
        }
    }
}
