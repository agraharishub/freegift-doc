<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Reads the free gift settings.
 *
 * Endpoint URLs may be supplied either from the admin configuration or from the
 * `free-gift` node of app/etc/env.php, which mirrors the App Builder services file:
 *
 *   'free-gift' => [
 *       'totals-collector-url' => 'https://<apihost>/api/v1/web/<namespace>/<package>/<action>',
 *       'validate-add-url'     => 'https://<apihost>/api/v1/web/<namespace>/<package>/<action>',
 *   ]
 *
 * The deployment config always wins so that each environment can point at its own workspace.
 */
class Config
{
    public const XML_PATH_ENABLED = 'eighteentec_freegift/general/enabled';
    public const XML_PATH_TIMEOUT = 'eighteentec_freegift/general/timeout';
    public const XML_PATH_DEBUG = 'eighteentec_freegift/general/debug';
    public const XML_PATH_ZERO_GIFT_PRICE = 'eighteentec_freegift/general/zero_gift_price';
    public const XML_PATH_RUNTIME_APIHOST = 'eighteentec_freegift/api/runtime_apihost';
    public const XML_PATH_RUNTIME_NAMESPACE = 'eighteentec_freegift/api/runtime_namespace';
    public const XML_PATH_PACKAGE = 'eighteentec_freegift/api/package';
    public const XML_PATH_TOTALS_COLLECTOR_ACTION = 'eighteentec_freegift/api/totals_collector_action';
    public const XML_PATH_VALIDATE_ADD_ACTION = 'eighteentec_freegift/api/validate_add_action';
    public const XML_PATH_SEND_CUSTOMER_TOKEN = 'eighteentec_freegift/api/send_customer_token';
    public const XML_PATH_STORE_CODE = 'eighteentec_freegift/api/store_code';

    /**
     * Read by etc/webhooks.xml through the {config:...} placeholder - not from PHP.
     */
    public const XML_PATH_ITEM_PRICES_WEBHOOK_ACTION = 'eighteentec_freegift/api/item_prices_webhook_action';

    private const WEB_ACTION_PATH = '/api/v1/web/';
    public const XML_PATH_AUTH_HEADER_NAME = 'eighteentec_freegift/api/auth_header_name';
    public const XML_PATH_AUTH_HEADER_VALUE = 'eighteentec_freegift/api/auth_header_value';
    public const XML_PATH_POPUP_TITLE = 'eighteentec_freegift/popup/title';
    public const XML_PATH_POPUP_PAGES = 'eighteentec_freegift/popup/pages';
    public const XML_PATH_POPUP_AUTO_OPEN = 'eighteentec_freegift/popup/auto_open';
    public const XML_PATH_POPUP_ONCE_PER_STATE = 'eighteentec_freegift/popup/once_per_state';
    public const XML_PATH_POPUP_SHOW_TRIGGER = 'eighteentec_freegift/popup/show_trigger';
    public const XML_PATH_POPUP_RELOAD_CART = 'eighteentec_freegift/popup/reload_cart_page';
    public const XML_PATH_POPUP_REFRESH_DELAY = 'eighteentec_freegift/popup/refresh_delay';

    private const DEPLOYMENT_TOTALS_COLLECTOR_URL = 'free-gift/totals-collector-url';
    private const DEPLOYMENT_VALIDATE_ADD_URL = 'free-gift/validate-add-url';

    /**
     * Only used when the store cannot be resolved at all.
     */
    public const FALLBACK_STORE_CODE = 'default';

    private const DEFAULT_TIMEOUT = 15;
    private const DEFAULT_REFRESH_DELAY = 400;

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    public function isEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag(self::XML_PATH_ENABLED, $storeId)
            && $this->getTotalsCollectorUrl($storeId) !== ''
            && $this->getValidateAddUrl($storeId) !== '';
    }

    public function isDebugEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag(self::XML_PATH_DEBUG, $storeId);
    }

    /**
     * Whether this module prices the claimed gift lines at zero itself.
     *
     * Turn it off when the out-of-process totals collector webhook does the job
     * (see etc/webhooks.xml) so the two never fight over the same line.
     */
    public function shouldZeroGiftPrice(?int $storeId = null): bool
    {
        return $this->isSetFlag(self::XML_PATH_ZERO_GIFT_PRICE, $storeId);
    }

    /**
     * Hard timeout, in seconds, for both App Builder calls.
     */
    public function getTimeout(?int $storeId = null): int
    {
        $timeout = (int) $this->getValue(self::XML_PATH_TIMEOUT, $storeId);

        return $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT;
    }

    public function getTotalsCollectorUrl(?int $storeId = null): string
    {
        return $this->resolveUrl(self::DEPLOYMENT_TOTALS_COLLECTOR_URL, self::XML_PATH_TOTALS_COLLECTOR_ACTION, $storeId);
    }

    public function getValidateAddUrl(?int $storeId = null): string
    {
        return $this->resolveUrl(self::DEPLOYMENT_VALIDATE_ADD_URL, self::XML_PATH_VALIDATE_ADD_ACTION, $storeId);
    }

    /**
     * Store code sent as `store` to App Builder. Empty means the current store view's code.
     */
    public function getStoreCode(?int $storeId = null): string
    {
        return trim((string) $this->getValue(self::XML_PATH_STORE_CODE, $storeId));
    }

    public function shouldSendCustomerToken(?int $storeId = null): bool
    {
        return $this->isSetFlag(self::XML_PATH_SEND_CUSTOMER_TOKEN, $storeId);
    }

    /**
     * Optional extra auth header, e.g. when the App Builder action is not `require-adobe-auth: false`.
     *
     * @return array<string, string>
     */
    public function getAuthHeaders(?int $storeId = null): array
    {
        $name = trim((string) $this->getValue(self::XML_PATH_AUTH_HEADER_NAME, $storeId));
        $value = (string) $this->getValue(self::XML_PATH_AUTH_HEADER_VALUE, $storeId);

        if ($name === '' || $value === '') {
            return [];
        }

        return [$name => $this->encryptor->decrypt($value)];
    }

    public function getPopupTitle(?int $storeId = null): string
    {
        $title = (string) $this->getValue(self::XML_PATH_POPUP_TITLE, $storeId);

        return $title !== '' ? $title : (string) __('You qualify for a FREE gift!');
    }

    /**
     * @return string[]
     */
    public function getAllowedPages(?int $storeId = null): array
    {
        $pages = (string) $this->getValue(self::XML_PATH_POPUP_PAGES, $storeId);

        return array_values(array_filter(array_map('trim', explode(',', $pages))));
    }

    public function isAutoOpenEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag(self::XML_PATH_POPUP_AUTO_OPEN, $storeId);
    }

    public function isOncePerStateEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag(self::XML_PATH_POPUP_ONCE_PER_STATE, $storeId);
    }

    public function isTriggerButtonEnabled(?int $storeId = null): bool
    {
        return $this->isSetFlag(self::XML_PATH_POPUP_SHOW_TRIGGER, $storeId);
    }

    public function shouldReloadCartPage(?int $storeId = null): bool
    {
        return $this->isSetFlag(self::XML_PATH_POPUP_RELOAD_CART, $storeId);
    }

    /**
     * Milliseconds to wait for cart changes to settle before re-checking the offer.
     */
    public function getRefreshDelay(?int $storeId = null): int
    {
        $delay = $this->getValue(self::XML_PATH_POPUP_REFRESH_DELAY, $storeId);

        return is_numeric($delay) && (int) $delay >= 0 ? (int) $delay : self::DEFAULT_REFRESH_DELAY;
    }

    /**
     * A full URL in env.php wins; otherwise the web action URL is assembled from the admin settings.
     */
    private function resolveUrl(string $deploymentPath, string $actionPath, ?int $storeId): string
    {
        try {
            $url = trim((string) $this->deploymentConfig->get($deploymentPath));
        } catch (\Exception $e) {
            // env.php is not readable yet (e.g. during setup) - fall back to core config.
            $url = '';
        }

        return $url !== '' ? $url : $this->buildActionUrl($actionPath, $storeId);
    }

    /**
     * {AIO_runtime_apihost}/api/v1/web/{AIO_runtime_namespace}/{package}/{action}
     *
     * Empty when any part is missing, which leaves the module disabled.
     */
    private function buildActionUrl(string $actionPath, ?int $storeId): string
    {
        $apiHost = rtrim(trim((string) $this->getValue(self::XML_PATH_RUNTIME_APIHOST, $storeId)), '/');
        $segments = [
            trim((string) $this->getValue(self::XML_PATH_RUNTIME_NAMESPACE, $storeId), " /"),
            trim((string) $this->getValue(self::XML_PATH_PACKAGE, $storeId), " /"),
            trim((string) $this->getValue($actionPath, $storeId), " /"),
        ];

        if ($apiHost === '' || in_array('', $segments, true)) {
            return '';
        }

        return $apiHost . self::WEB_ACTION_PATH . implode('/', $segments);
    }

    private function getValue(string $path, ?int $storeId)
    {
        return $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
    }

    private function isSetFlag(string $path, ?int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE, $storeId);
    }
}
