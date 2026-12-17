<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Model\Api;

use Eighteentec\Freegift\Exception\ApiException;
use Eighteentec\Freegift\Logger\Logger;
use Eighteentec\Freegift\Model\Config;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Thin JSON-over-HTTP client for the App Builder web actions.
 */
class Client
{
    /**
     * Payload fields whose values are never logged: the customer's bearer token, and the
     * masked cart id, which is all it takes to read or change a guest's cart.
     */
    private const SECRET_FIELDS = ['customertoken', 'cartId'];

    public function __construct(
        private readonly CurlFactory $curlFactory,
        private readonly Json $json,
        private readonly Config $config,
        private readonly Logger $logger
    ) {
    }

    /**
     * POSTs a JSON payload and returns the decoded response.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function post(string $url, array $payload, ?int $storeId = null): array
    {
        if ($url === '') {
            throw new ApiException(__('The free gift endpoint is not configured.'));
        }

        $body = $this->encode($payload);
        $debug = $this->config->isDebugEnabled($storeId);

        if ($debug) {
            $this->logger->debug('Request', ['url' => $url, 'payload' => $this->redact($body, $payload)]);
        }

        $curl = $this->curlFactory->create();
        $curl->setTimeout($this->config->getTimeout($storeId));
        $curl->addHeader('Content-Type', 'application/json');
        $curl->addHeader('Accept', 'application/json');

        foreach ($this->config->getAuthHeaders($storeId) as $name => $value) {
            $curl->addHeader($name, $value);
        }

        try {
            $curl->post($url, $body);
        } catch (\Exception $e) {
            $this->logger->error('Transport error', ['url' => $url, 'error' => $e->getMessage()]);

            throw new ApiException(__('The free gift service could not be reached.'), $e);
        }

        $status = (int) $curl->getStatus();
        $responseBody = (string) $curl->getBody();

        $loggedBody = $this->redact($responseBody, $payload);

        if ($debug) {
            $this->logger->debug('Response', ['url' => $url, 'status' => $status, 'body' => $loggedBody]);
        }

        if ($status < 200 || $status >= 300) {
            $this->logger->error('Unexpected status', ['url' => $url, 'status' => $status, 'body' => $loggedBody]);

            throw new ApiException(__('The free gift service returned an unexpected response.'));
        }

        return $this->decode($responseBody);
    }

    /**
     * The text as it may be logged. Masks by value, as a response can echo one anywhere.
     *
     * @param array<string, mixed> $payload the request payload
     */
    private function redact(string $text, array $payload): string
    {
        foreach (self::SECRET_FIELDS as $field) {
            $secret = (string) ($payload[$field] ?? '');

            if ($secret !== '') {
                $text = str_replace($secret, '***', $text);
            }
        }

        return $text;
    }

    /**
     * @param array<string, mixed> $payload
     * @throws ApiException
     */
    private function encode(array $payload): string
    {
        try {
            return $this->json->serialize($payload);
        } catch (\InvalidArgumentException $e) {
            throw new ApiException(__('The free gift request could not be built.'), $e);
        }
    }

    /**
     * @return array<string, mixed>
     * @throws ApiException
     */
    private function decode(string $body): array
    {
        if (trim($body) === '') {
            throw new ApiException(__('The free gift service returned an empty response.'));
        }

        try {
            $decoded = $this->json->unserialize($body);
        } catch (\InvalidArgumentException $e) {
            throw new ApiException(__('The free gift service returned an invalid response.'), $e);
        }

        // The contract is a JSON object. A bare list ([...]) is not a valid envelope.
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new ApiException(__('The free gift service returned an invalid response.'));
        }

        return $decoded;
    }
}
