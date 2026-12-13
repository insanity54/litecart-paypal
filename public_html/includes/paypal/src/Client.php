<?php

declare(strict_types=1);

namespace LiteCartPayPal;

use InvalidArgumentException;
use LiteCartPayPal\Auth\ClientCredentialsTokenProvider;
use LiteCartPayPal\Auth\TokenProviderInterface;
use LiteCartPayPal\Http\CurlHttpClient;
use LiteCartPayPal\Http\HttpClientInterface;
use RuntimeException;

/**
 * PayPal Orders API v2 client (hosted Checkout redirect flow).
 *
 * - `createOrder()` builds a `CAPTURE` order and returns the full
 *   representation, including the `approve` link to redirect to.
 * - `captureOrder()` captures an approved order. Repeating a capture
 *   with the same `PayPal-Request-Id` is idempotent on PayPal's side.
 * - `getOrder()` re-reads an order; callers should check its status
 *   before capturing so an already-completed order is never captured
 *   a second time.
 */
final class Client
{
    private Config $config;
    private HttpClientInterface $http;
    private TokenProviderInterface $tokenProvider;

    public function __construct(
        Config $config,
        ?HttpClientInterface $http = null,
        ?TokenProviderInterface $tokenProvider = null
    ) {
        $this->config = $config;
        $this->http = $http ?? new CurlHttpClient();
        $this->tokenProvider = $tokenProvider
            ?? new ClientCredentialsTokenProvider($config, $this->http);
    }

    /**
     * Create a PayPal Checkout order.
     *
     * Expected keys in $orderData:
     * - currency_code (string), total (numeric, already converted)
     * - reference_id / order_id (string, LiteCart order id)
     * - description (string, store-facing order description)
     * - store_name, success_url, cancel_url (strings)
     * - payer: ?array{email_address?: string, name?: array{given_name?: string, surname?: string}}
     * - shipping: ?array PayPal shipping_detail structure
     *   (`name.full_name` + `address` address_portable), or a legacy
     *   flat `shipping_address` address_portable array.
     *
     * `billing_address` and `items` are intentionally not sent:
     * Orders v2 has no per-purchase-unit billing address, and items
     * require whole-number quantities plus a breakdown that must sum
     * exactly to the total. Sending the amount alone is valid and
     * avoids rounding mismatches with LiteCart order totals.
     *
     * @param array<string, mixed> $orderData
     * @return array<string, mixed>
     */
    public function createOrder(array $orderData, ?string $requestId = null): array
    {
        $payload = $this->buildCreateOrderPayload($orderData);
        $headers = [];

        if ($requestId !== null && trim($requestId) !== '') {
            $headers['PayPal-Request-Id'] = trim($requestId);
        }

        return $this->request('POST', '/v2/checkout/orders', $payload, $headers);
    }

    /**
     * Fetch an order by id.
     *
     * @return array<string, mixed>
     */
    public function getOrder(string $orderId): array
    {
        if (trim($orderId) === '') {
            throw new InvalidArgumentException('A PayPal order id is required.');
        }

        return $this->request('GET', '/v2/checkout/orders/' . rawurlencode($orderId));
    }

    /**
     * Capture a previously approved order.
     *
     * Sends `Prefer: return=representation` so the response is the
     * full captured order, and defaults the idempotency key to the
     * PayPal order id so retrying this call cannot double-capture.
     *
     * @return array<string, mixed>
     */
    public function captureOrder(string $orderId, ?string $requestId = null): array
    {
        if (trim($orderId) === '') {
            throw new InvalidArgumentException('A PayPal order id is required.');
        }

        $headers = [
            'Prefer' => 'return=representation',
            'PayPal-Request-Id' => ($requestId !== null && trim($requestId) !== '')
                ? trim($requestId)
                : 'litecart-capture-' . $orderId,
        ];

        // The capture endpoint takes no body. Sending an empty JSON
        // array ("[]") is rejected by PayPal as a malformed request,
        // so pass null like getOrder() does.
        return $this->request(
            'POST',
            '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture',
            null,
            $headers
        );
    }

    /**
     * Get the approval link (`rel: approve`) from an order.
     *
     * @param array<string, mixed> $order
     */
    public function getApprovalLink(array $order): ?string
    {
        if (!isset($order['links']) || !is_array($order['links'])) {
            return null;
        }

        foreach ($order['links'] as $link) {
            if (is_array($link) && ($link['rel'] ?? '') === 'approve' && isset($link['href']) && is_string($link['href'])) {
                return $link['href'];
            }
        }

        return null;
    }

    /**
     * Build a create-order payload from order data.
     *
     * @param array<string, mixed> $orderData
     * @return array<string, mixed>
     */
    private function buildCreateOrderPayload(array $orderData): array
    {
        $currencyCode = strtoupper(trim((string) ($orderData['currency_code'] ?? 'USD')));
        if ($currencyCode === '') {
            $currencyCode = 'USD';
        }

        $total = $orderData['total'] ?? $orderData['amount_value'] ?? 0;

        $referenceId = trim((string) ($orderData['reference_id'] ?? $orderData['order_id'] ?? ''));

        $purchaseUnit = [
            'amount' => [
                'currency_code' => $currencyCode,
                'value' => Currency::format($total, $currencyCode),
            ],
        ];

        if ($referenceId !== '') {
            $purchaseUnit['reference_id'] = mb_substr($referenceId, 0, 256);
            $purchaseUnit['custom_id'] = mb_substr($referenceId, 0, 255);
        }

        $description = trim((string) ($orderData['description'] ?? ''));
        if ($description !== '') {
            $purchaseUnit['description'] = mb_substr($description, 0, 127);
        }

        $shipping = $this->normalizeShipping($orderData);
        if ($shipping !== null) {
            $purchaseUnit['shipping'] = $shipping;
        }

        $payload = [
            'intent' => 'CAPTURE',
            'purchase_units' => [$purchaseUnit],
        ];

        $payer = $this->normalizePayer($orderData['payer'] ?? null);
        if ($payer !== null) {
            $payload['payer'] = $payer;
        }

        $applicationContext = [];
        $brandName = trim((string) ($orderData['store_name'] ?? ''));
        if ($brandName !== '') {
            $applicationContext['brand_name'] = mb_substr($brandName, 0, 127);
        }
        $applicationContext['user_action'] = 'PAY_NOW';

        $returnUrl = trim((string) ($orderData['success_url'] ?? $orderData['return_url'] ?? ''));
        if ($returnUrl !== '') {
            $applicationContext['return_url'] = $returnUrl;
        }

        $cancelUrl = trim((string) ($orderData['cancel_url'] ?? ''));
        if ($cancelUrl !== '') {
            $applicationContext['cancel_url'] = $cancelUrl;
        }

        $payload['application_context'] = $applicationContext;

        return $payload;
    }

    /**
     * @param array<string, mixed> $orderData
     * @return array<string, mixed>|null
     */
    private function normalizeShipping(array $orderData): ?array
    {
        if (isset($orderData['shipping']) && is_array($orderData['shipping']) && $orderData['shipping'] !== []) {
            return $this->filterShippingDetail($orderData['shipping']);
        }

        // Legacy flat address_portable array.
        if (isset($orderData['shipping_address']) && is_array($orderData['shipping_address']) && $orderData['shipping_address'] !== []) {
            $address = $this->filterAddress($orderData['shipping_address']);
            if ($address !== null) {
                return ['address' => $address];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $shipping
     * @return array<string, mixed>|null
     */
    private function filterShippingDetail(array $shipping): ?array
    {
        $result = [];

        if (isset($shipping['name']) && is_array($shipping['name'])) {
            $fullName = trim((string) ($shipping['name']['full_name'] ?? ''));
            if ($fullName !== '') {
                $result['name'] = ['full_name' => mb_substr($fullName, 0, 300)];
            }
        }

        if (isset($shipping['address']) && is_array($shipping['address'])) {
            $address = $this->filterAddress($shipping['address']);
            if ($address !== null) {
                $result['address'] = $address;
            }
        }

        return $result !== [] ? $result : null;
    }

    /**
     * Keep only the address_portable fields PayPal accepts for a
     * shipping address, dropping empty values.
     *
     * @param array<string, mixed> $address
     * @return array<string, string>|null
     */
    private function filterAddress(array $address): ?array
    {
        $allowed = [
            'address_line_1', 'address_line_2',
            'admin_area_1', 'admin_area_2',
            'postal_code', 'country_code',
        ];

        $result = [];
        foreach ($allowed as $field) {
            if (!isset($address[$field]) || !is_string($address[$field]) && !is_numeric($address[$field])) {
                continue;
            }
            $value = trim((string) $address[$field]);
            if ($value === '') {
                continue;
            }
            $result[$field] = $field === 'country_code'
                ? strtoupper(mb_substr($value, 0, 2))
                : $value;
        }

        return $result !== [] ? $result : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizePayer(mixed $payer): ?array
    {
        if (!is_array($payer)) {
            return null;
        }

        $result = [];

        $email = isset($payer['email_address']) && is_string($payer['email_address'])
            ? trim($payer['email_address'])
            : '';
        if ($email !== '') {
            $result['email_address'] = $email;
        }

        if (isset($payer['name']) && is_array($payer['name'])) {
            $name = [];
            $givenName = trim((string) ($payer['name']['given_name'] ?? ''));
            if ($givenName !== '') {
                $name['given_name'] = mb_substr($givenName, 0, 300);
            }
            $surname = trim((string) ($payer['name']['surname'] ?? ''));
            if ($surname !== '') {
                $name['surname'] = mb_substr($surname, 0, 300);
            }
            if ($name !== []) {
                $result['name'] = $name;
            }
        }

        return $result !== [] ? $result : null;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param array<string, string> $extraHeaders
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload = null, array $extraHeaders = []): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->tokenProvider->getAccessToken(),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
        foreach ($extraHeaders as $name => $value) {
            $headers[$name] = $value;
        }

        $body = null;
        if ($payload !== null) {
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($body === false) {
                throw new RuntimeException('Failed to encode JSON payload.');
            }
        }

        $response = $this->http->send($method, $this->config->url($path), $headers, $body, $this->config->timeout());

        if (!$response->isSuccess()) {
            throw PayPalException::fromResponse($response);
        }

        $decoded = json_decode($response->body, true);
        if (!is_array($decoded)) {
            throw new PayPalException(
                'PayPal returned an invalid JSON response.',
                $response->statusCode,
                $response->body !== '' ? $response->body : null
            );
        }

        return $decoded;
    }
}
