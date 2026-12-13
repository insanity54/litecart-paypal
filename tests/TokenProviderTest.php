<?php

declare(strict_types=1);

namespace LiteCartPayPal\Tests;

use LiteCartPayPal\Auth\ClientCredentialsTokenProvider;
use LiteCartPayPal\Config;
use LiteCartPayPal\Http\Response;
use LiteCartPayPal\PayPalException;
use LiteCartPayPal\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class TokenProviderTest extends TestCase
{
    private FakeHttpClient $http;
    private int $now = 1700000000;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
    }

    private function provider(array $settings = []): ClientCredentialsTokenProvider
    {
        $config = Config::fromArray(array_merge([
            'client_id' => 'client_abc',
            'client_secret' => 'secret_xyz',
            'api_base_url' => 'https://api.example.test',
        ], $settings));

        $now = &$this->now;

        return new ClientCredentialsTokenProvider(
            $config,
            $this->http,
            static function () use (&$now): int {
                return $now;
            }
        );
    }

    public function testItExchangesClientCredentialsForAToken(): void
    {
        $this->http->queueJson([
            'access_token' => 'access-token-1',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]);

        self::assertSame('access-token-1', $this->provider()->getAccessToken());

        $request = $this->http->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://api.example.test/v1/oauth2/token', $request['url']);
        self::assertSame(
            'Basic ' . base64_encode('client_abc:secret_xyz'),
            $request['headers']['Authorization']
        );
        self::assertSame('application/x-www-form-urlencoded', $request['headers']['Content-Type']);
        self::assertSame('grant_type=client_credentials', $request['body']);
    }

    public function testTokenIsCachedUntilNearExpiry(): void
    {
        $this->http->queueJson(['access_token' => 'access-token-1', 'expires_in' => 3600]);
        $this->http->queueJson(['access_token' => 'access-token-2', 'expires_in' => 3600]);

        $provider = $this->provider();

        self::assertSame('access-token-1', $provider->getAccessToken());
        self::assertSame('access-token-1', $provider->getAccessToken());
        self::assertCount(1, $this->http->requests);

        // Within the 60-second safety skew, the token is refreshed.
        $this->now += 3600 - 30;
        self::assertSame('access-token-2', $provider->getAccessToken());
        self::assertCount(2, $this->http->requests);
    }

    public function testPresetTokenBypassesOAuth(): void
    {
        $provider = $this->provider(['access_token' => 'preset-token']);

        self::assertSame('preset-token', $provider->getAccessToken());
        self::assertCount(0, $this->http->requests);
    }

    public function testOAuthErrorsBecomePayPalExceptions(): void
    {
        $this->http->queue(new Response(401, [], (string) json_encode([
            'error' => 'invalid_client',
            'error_description' => 'Client Authentication failed.',
        ])));

        $this->expectException(PayPalException::class);

        $this->provider()->getAccessToken();
    }

    public function testMissingAccessTokenIsRejected(): void
    {
        $this->http->queueJson(['token_type' => 'Bearer', 'expires_in' => 3600]);

        $this->expectException(PayPalException::class);

        $this->provider()->getAccessToken();
    }
}
