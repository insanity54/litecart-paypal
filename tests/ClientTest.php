<?php

declare(strict_types=1);

namespace LiteCartPayPal\Tests;

use LiteCartPayPal\Client;
use LiteCartPayPal\Config;
use LiteCartPayPal\Http\Response;
use LiteCartPayPal\PayPalException;
use LiteCartPayPal\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private FakeHttpClient $http;
    private Client $client;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->client = new Client(new Config(
            'client_abc',
            'secret_xyz',
            'https://api.example.test',
            7,
            'preset_token'
        ), $this->http);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodedBody(int $index = 0): array
    {
        $body = $this->http->requests[$index]['body'] ?? null;

        return is_string($body) ? (array) json_decode($body, true) : [];
    }

    public function testCreateOrderSendsCapturePayloadWithReferenceAndShipping(): void
    {
        $this->http->queueJson([
            'id' => 'PAYPAL-ORDER-1',
            'status' => 'CREATED',
            'links' => [
                ['rel' => 'self', 'href' => 'https://api.example.test/v2/checkout/orders/PAYPAL-ORDER-1'],
                ['rel' => 'approve', 'href' => 'https://www.paypal.example/approve/PAYPAL-ORDER-1'],
            ],
        ]);

        $result = $this->client->createOrder([
            'currency_code' => 'USD',
            'total' => '19.90',
            'reference_id' => '42',
            'description' => 'LiteCart Order #42 - Demo Store',
            'store_name' => 'Demo Store',
            'success_url' => 'https://shop.example/order_process?order_id=42',
            'cancel_url' => 'https://shop.example/checkout',
            'payer' => [
                'email_address' => 'buyer@example.com',
                'name' => ['given_name' => 'Jane', 'surname' => 'Doe'],
            ],
            'shipping' => [
                'name' => ['full_name' => 'Jane Doe'],
                'address' => [
                    'address_line_1' => '1 Main St',
                    'admin_area_2' => 'Springfield',
                    'admin_area_1' => 'IL',
                    'postal_code' => '62701',
                    'country_code' => 'US',
                ],
            ],
        ], 'litecart-42-abc');

        self::assertSame('PAYPAL-ORDER-1', $result['id']);
        self::assertSame(
            'https://www.paypal.example/approve/PAYPAL-ORDER-1',
            $this->client->getApprovalLink($result)
        );

        $request = $this->http->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://api.example.test/v2/checkout/orders', $request['url']);
        self::assertSame('Bearer preset_token', $request['headers']['Authorization']);
        self::assertSame('application/json', $request['headers']['Content-Type']);
        self::assertSame('litecart-42-abc', $request['headers']['PayPal-Request-Id']);
        self::assertSame(7, $request['timeout']);

        $body = $this->decodedBody();
        self::assertSame('CAPTURE', $body['intent']);
        self::assertArrayNotHasKey('payment_source', $body);

        $unit = $body['purchase_units'][0];
        self::assertSame('USD', $unit['amount']['currency_code']);
        self::assertSame('19.90', $unit['amount']['value']);
        self::assertSame('42', $unit['reference_id']);
        self::assertSame('42', $unit['custom_id']);
        self::assertSame('LiteCart Order #42 - Demo Store', $unit['description']);
        self::assertArrayNotHasKey('items', $unit);
        self::assertArrayNotHasKey('billing_address', $unit);
        self::assertArrayNotHasKey('shipping_address', $unit);
        self::assertSame('Jane Doe', $unit['shipping']['name']['full_name']);
        self::assertSame('1 Main St', $unit['shipping']['address']['address_line_1']);
        self::assertSame('US', $unit['shipping']['address']['country_code']);

        self::assertSame('buyer@example.com', $body['payer']['email_address']);
        self::assertSame('Jane', $body['payer']['name']['given_name']);

        self::assertSame('Demo Store', $body['application_context']['brand_name']);
        self::assertSame('PAY_NOW', $body['application_context']['user_action']);
        self::assertSame('https://shop.example/order_process?order_id=42', $body['application_context']['return_url']);
        self::assertSame('https://shop.example/checkout', $body['application_context']['cancel_url']);
    }

    public function testCreateOrderFormatsZeroDecimalCurrencyAndOmitsEmptyUrls(): void
    {
        $this->http->queueJson(['id' => 'ORDER-JPY', 'status' => 'CREATED']);

        $this->client->createOrder([
            'currency_code' => 'JPY',
            'total' => 1500,
        ]);

        $body = $this->decodedBody();
        self::assertSame('1500', $body['purchase_units'][0]['amount']['value']);
        self::assertArrayNotHasKey('reference_id', $body['purchase_units'][0]);
        self::assertArrayNotHasKey('return_url', $body['application_context']);
        self::assertArrayNotHasKey('cancel_url', $body['application_context']);
        self::assertArrayNotHasKey('PayPal-Request-Id', $this->http->requests[0]['headers']);
    }

    public function testLegacyFlatShippingAddressIsWrapped(): void
    {
        $this->http->queueJson(['id' => 'ORDER-LEGACY', 'status' => 'CREATED']);

        $this->client->createOrder([
            'currency_code' => 'EUR',
            'total' => '10.00',
            'shipping_address' => [
                'address_line_1' => '2 High St',
                'country_code' => 'gb',
                'account_number' => 'should-be-dropped',
            ],
        ]);

        $unit = $this->decodedBody()['purchase_units'][0];
        self::assertSame('2 High St', $unit['shipping']['address']['address_line_1']);
        self::assertSame('GB', $unit['shipping']['address']['country_code']);
        self::assertArrayNotHasKey('account_number', $unit['shipping']['address']);
    }

    public function testCaptureOrderSendsRepresentationPreferenceAndDefaultIdempotencyKey(): void
    {
        $this->http->queueJson(['id' => 'PAYPAL-ORDER-1', 'status' => 'COMPLETED']);

        $result = $this->client->captureOrder('PAYPAL-ORDER-1');

        self::assertSame('COMPLETED', $result['status']);

        $request = $this->http->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame(
            'https://api.example.test/v2/checkout/orders/PAYPAL-ORDER-1/capture',
            $request['url']
        );
        self::assertSame('return=representation', $request['headers']['Prefer']);
        self::assertSame('litecart-capture-PAYPAL-ORDER-1', $request['headers']['PayPal-Request-Id']);
        // No body: an empty JSON array ("[]") is rejected by PayPal
        // as a malformed capture request.
        self::assertNull($request['body']);
    }

    public function testGetOrderEncodesId(): void
    {
        $this->http->queueJson(['id' => 'A B', 'status' => 'APPROVED']);

        $this->client->getOrder('A B');

        self::assertSame('GET', $this->http->requests[0]['method']);
        self::assertStringEndsWith('/v2/checkout/orders/A%20B', $this->http->requests[0]['url']);
    }

    public function testApiErrorsBecomePayPalExceptionsWithDetails(): void
    {
        $this->http->queue(new Response(422, [], (string) json_encode([
            'name' => 'UNPROCESSABLE_ENTITY',
            'message' => 'The requested action is invalid or incomplete.',
            'debug_id' => 'debug-123',
            'details' => [
                ['issue' => 'INVALID_PARAMETER_VALUE', 'description' => 'Order total must be greater than zero.'],
            ],
        ])));

        try {
            $this->client->createOrder(['currency_code' => 'USD', 'total' => '0.00']);
            self::fail('Expected a PayPalException.');
        } catch (PayPalException $e) {
            self::assertSame(422, $e->statusCode());
            self::assertStringContainsString('UNPROCESSABLE_ENTITY', $e->getMessage());
            self::assertStringContainsString('Order total must be greater than zero.', $e->getMessage());
            self::assertStringContainsString('debug-123', $e->getMessage());
            self::assertNotSame('', (string) $e->responseBody());
        }
    }

    public function testInvalidJsonIsRejected(): void
    {
        $this->http->queue(new Response(200, [], 'not json'));

        $this->expectException(PayPalException::class);

        $this->client->getOrder('ORDER-1');
    }

    public function testGetApprovalLinkReturnsNullWithoutApproveLink(): void
    {
        self::assertNull($this->client->getApprovalLink(['links' => [['rel' => 'self', 'href' => 'https://example.test']]]));
        self::assertNull($this->client->getApprovalLink([]));
    }
}
