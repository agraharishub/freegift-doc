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
use Eighteentec\Freegift\Model\Api\ValidateAdd;
use Eighteentec\Freegift\Model\CartContext;
use Eighteentec\Freegift\Model\Config;
use Eighteentec\Freegift\Model\GiftItemPrice;
use Eighteentec\Freegift\Model\GiftState;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json as JsonResult;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;

/**
 * Storefront proxy for the validate-add action.
 *
 * On success the gift line item has already been created by App Builder, so the
 * refreshed gift state is returned along with it and the storefront reloads its
 * cart sections.
 */
class Add implements HttpPostActionInterface
{
    public function __construct(
        private readonly JsonFactory $jsonFactory,
        private readonly RequestInterface $request,
        private readonly Config $config,
        private readonly CartContext $cartContext,
        private readonly ValidateAdd $validateAdd,
        private readonly TotalsCollector $totalsCollector,
        private readonly GiftItemPrice $giftItemPrice,
        private readonly GiftState $giftState,
        private readonly Logger $logger,
        private readonly MessageManagerInterface $messageManager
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
            return $result->setData([
                'success' => false,
                'message' => (string) __('The free gift offer is not available.'),
            ]);
        }

        $selectedSku = trim((string) $this->request->getParam('selectedSku', ''));
        $ruleId = trim((string) $this->request->getParam('ruleId', ''));

        if ($selectedSku === '') {
            return $result->setData([
                'success' => false,
                'message' => (string) __('Please choose a free gift.'),
            ]);
        }

        try {
            $response = $this->validateAdd->execute($selectedSku, $ruleId);
        } catch (ApiException $e) {
            $this->logger->error('Free gift add failed: ' . $e->getMessage());

            return $result->setData(['success' => false, 'message' => $e->getMessage()]);
        } catch (\Exception $e) {
            $this->logger->critical('Unexpected free gift add error: ' . $e->getMessage());

            return $result->setData([
                'success' => false,
                'message' => (string) __('The free gift could not be added. Please try again.'),
            ]);
        }

        if (!$response['success']) {
            return $result->setData([
                'success' => false,
                'message' => $response['message'] !== ''
                    ? $response['message']
                    : (string) __('The free gift could not be added. Please try again.'),
            ]);
        }

        // The gift line exists now, so price it at zero before the offer is re-read -
        // the collector sees the corrected totals, and so does the cart page reload below.
        $zeroedLocally = $this->giftItemPrice->persist();

        return $result->setData([
            'success' => true,
            'message' => $response['message'] !== ''
                ? $response['message']
                : (string) __('Your free gift has been added to the cart.'),
            'warning' => $this->getWarning($response, $zeroedLocally),
            'sku' => $response['sku'],
            'items' => $response['items'],
            'reloadCartPage' => $this->config->shouldReloadCartPage($storeId),
            'status' => $this->refreshState(),
        ]);
    }

    /**
     * The shopper-facing warning for a gift that was added but may not be free.
     *
     * App Builder warns when it could not record the gift line, so its item-prices
     * webhook will not zero it. When this module zeroed the line itself the warning
     * does not apply to the shopper and is only logged.
     *
     * @param array<string, mixed> $response
     */
    private function getWarning(array $response, bool $zeroedLocally): string
    {
        $warning = (string) ($response['warning'] ?? '');

        if ($warning === '') {
            return '';
        }

        if ($zeroedLocally) {
            $this->logger->warning('Free gift not recorded by App Builder; zeroed by the module instead: ' . $warning);

            return '';
        }

        $this->logger->warning('Free gift added but not recorded by App Builder: ' . $warning);
        $this->messageManager->addWarningMessage($warning);

        return $warning;
    }

    /**
     * Re-reads the offer so the popup can show the remaining quantity, or close itself.
     *
     * @return array<string, mixed>|null
     */
    private function refreshState(): ?array
    {
        try {
            return $this->giftState->fromResponse($this->totalsCollector->execute());
        } catch (\Exception $e) {
            $this->logger->error('Free gift state refresh after add failed: ' . $e->getMessage());

            return null;
        }
    }
}
