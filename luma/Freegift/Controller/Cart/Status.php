<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Controller\Cart;

use Eighteentec\Freegift\Exception\ApiException;
use Eighteentec\Freegift\Logger\Logger;
use Eighteentec\Freegift\Model\Api\TotalsCollector;
use Eighteentec\Freegift\Model\CartContext;
use Eighteentec\Freegift\Model\Config;
use Eighteentec\Freegift\Model\GiftState;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json as JsonResult;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * Storefront proxy for the totals-collector action.
 *
 * The storefront never talks to App Builder directly: the customer token and the
 * endpoint URLs stay on the server, and only the gift state reaches the browser.
 */
class Status implements HttpPostActionInterface
{
    public function __construct(
        private readonly JsonFactory $jsonFactory,
        private readonly Config $config,
        private readonly CartContext $cartContext,
        private readonly TotalsCollector $totalsCollector,
        private readonly GiftState $giftState,
        private readonly Logger $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(): JsonResult
    {
        $result = $this->jsonFactory->create();
        $storeId = $this->cartContext->getStoreId();

        if (!$this->config->isEnabled($storeId)) {
            return $result->setData($this->giftState->disabled());
        }

        if (!$this->cartContext->hasItems()) {
            return $result->setData($this->giftState->notEligible());
        }

        try {
            $state = $this->totalsCollector->execute();
        } catch (ApiException $e) {
            $this->logger->error('Free gift status check failed: ' . $e->getMessage());

            return $result->setData($this->giftState->failed($e->getMessage()));
        } catch (\Exception $e) {
            $this->logger->critical('Unexpected free gift status error: ' . $e->getMessage());

            return $result->setData($this->giftState->failed((string) __('The free gift offer is unavailable right now.')));
        }

        return $result->setData($this->giftState->fromResponse($state));
    }
}
