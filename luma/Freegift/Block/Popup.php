<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Block;

use Eighteentec\Freegift\Model\Config;
use Eighteentec\Freegift\Model\Config\Source\Pages;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

/**
 * Bootstraps the gift popup UI component.
 *
 * Only page-type dependent flags are rendered here, so the block stays cacheable by
 * the full page cache - all cart specific data is fetched over AJAX.
 */
class Popup extends Template
{
    /**
     * @param array<string, string> $pageTypes full action name => page type, from etc/frontend/di.xml
     * @param array<string, string> $excludedActionPrefixes full action name prefixes where the popup
     *                                                      never renders (checkout, payment, success)
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly Json $json,
        private readonly array $pageTypes = [],
        private readonly array $excludedActionPrefixes = [],
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function isVisible(): bool
    {
        if (!$this->config->isEnabled($this->getStoreId())) {
            return false;
        }

        $actionName = $this->getFullActionName();

        foreach ($this->excludedActionPrefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($actionName, (string) $prefix)) {
                return false;
            }
        }

        return in_array($this->getPageType(), $this->config->getAllowedPages($this->getStoreId()), true);
    }

    public function getJsonConfig(): string
    {
        $storeId = $this->getStoreId();

        return $this->json->serialize([
            'component' => 'Eighteentec_Freegift/js/free-gift',
            'statusUrl' => $this->getUrl('freegift/cart/status', ['_secure' => true]),
            'addUrl' => $this->getUrl('freegift/cart/add', ['_secure' => true]),
            'popupTitle' => $this->config->getPopupTitle($storeId),
            'autoOpen' => $this->config->isAutoOpenEnabled($storeId),
            'oncePerState' => $this->config->isOncePerStateEnabled($storeId),
            'showTrigger' => $this->config->isTriggerButtonEnabled($storeId),
            'reloadCartPage' => $this->config->shouldReloadCartPage($storeId),
            'isCartPage' => $this->getPageType() === Pages::CART,
            'refreshDelay' => $this->config->getRefreshDelay($storeId),
        ]);
    }

    private function getPageType(): string
    {
        return (string) ($this->pageTypes[$this->getFullActionName()] ?? Pages::OTHER);
    }

    private function getFullActionName(): string
    {
        $request = $this->getRequest();

        return $request instanceof \Magento\Framework\App\Request\Http
            ? (string) $request->getFullActionName()
            : '';
    }

    private function getStoreId(): ?int
    {
        try {
            return (int) $this->_storeManager->getStore()->getId();
        } catch (\Exception $e) {
            return null;
        }
    }
}
