<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Model;

use Eighteentec\Freegift\Logger\Logger;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Integration\Api\Data\UserTokenParametersInterfaceFactory;
use Magento\Integration\Api\UserTokenIssuerInterface;
use Magento\Integration\Model\CustomUserContext;

/**
 * Issues (and caches) a customer bearer token for the App Builder calls.
 *
 * The token is minted server-side so it is never exposed to the browser: the storefront
 * only ever talks to our own controllers, which forward the token to App Builder.
 * Guests get an empty string, as the App Builder contract expects.
 */
class CustomerToken
{
    private const SESSION_TOKEN = 'eighteentec_freegift_token';
    private const SESSION_TOKEN_CUSTOMER = 'eighteentec_freegift_token_customer';
    private const SESSION_TOKEN_ISSUED_AT = 'eighteentec_freegift_token_issued_at';

    private const XML_PATH_TOKEN_LIFETIME = 'oauth/access_token_lifetime/customer';

    /**
     * Never keep a cached token longer than this, regardless of the configured lifetime.
     */
    private const MAX_CACHE_SECONDS = 3600;

    public function __construct(
        private readonly CustomerSession $customerSession,
        private readonly UserTokenIssuerInterface $tokenIssuer,
        private readonly UserTokenParametersInterfaceFactory $tokenParamsFactory,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Config $config,
        private readonly Logger $logger
    ) {
    }

    /**
     * Bearer token for the logged-in customer, or an empty string for guests.
     */
    public function get(?int $storeId = null): string
    {
        if (!$this->config->shouldSendCustomerToken($storeId) || !$this->customerSession->isLoggedIn()) {
            return '';
        }

        $customerId = (int) $this->customerSession->getCustomerId();
        if ($customerId === 0) {
            return '';
        }

        $cached = $this->getCached($customerId);
        if ($cached !== '') {
            return $cached;
        }

        try {
            $token = $this->tokenIssuer->create(
                new CustomUserContext($customerId, UserContextInterface::USER_TYPE_CUSTOMER),
                $this->tokenParamsFactory->create()
            );
        } catch (\Exception $e) {
            $this->logger->error('Unable to issue a free gift customer token: ' . $e->getMessage());

            return '';
        }

        $this->customerSession->setData(self::SESSION_TOKEN, $token);
        $this->customerSession->setData(self::SESSION_TOKEN_CUSTOMER, $customerId);
        $this->customerSession->setData(self::SESSION_TOKEN_ISSUED_AT, time());

        return $token;
    }

    /**
     * Drops the cached token, e.g. after a 401 from App Builder.
     */
    public function reset(): void
    {
        $this->customerSession->unsetData(self::SESSION_TOKEN);
        $this->customerSession->unsetData(self::SESSION_TOKEN_CUSTOMER);
        $this->customerSession->unsetData(self::SESSION_TOKEN_ISSUED_AT);
    }

    private function getCached(int $customerId): string
    {
        $token = (string) $this->customerSession->getData(self::SESSION_TOKEN);
        $tokenCustomerId = (int) $this->customerSession->getData(self::SESSION_TOKEN_CUSTOMER);
        $issuedAt = (int) $this->customerSession->getData(self::SESSION_TOKEN_ISSUED_AT);

        if ($token === '' || $tokenCustomerId !== $customerId) {
            return '';
        }

        if ((time() - $issuedAt) >= $this->getCacheLifetime()) {
            $this->reset();

            return '';
        }

        return $token;
    }

    /**
     * Refresh well before the configured token lifetime expires.
     */
    private function getCacheLifetime(): int
    {
        $hours = (float) $this->scopeConfig->getValue(self::XML_PATH_TOKEN_LIFETIME);
        $lifetime = $hours > 0 ? (int) ($hours * 3600 * 0.8) : self::MAX_CACHE_SECONDS;

        return max(60, min($lifetime, self::MAX_CACHE_SECONDS));
    }
}
