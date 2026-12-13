<?php

declare(strict_types=1);

namespace LiteCartPayPal;

use InvalidArgumentException;

/**
 * PayPal credentials and endpoint configuration.
 *
 * Normally built from LiteCart module settings (`client_id`,
 * `client_secret`, `sandbox`). A preset `accessToken` is supported for
 * tests and for callers that already hold a token; when present it is
 * used as-is and no OAuth request is made.
 */
final class Config
{
    public const DEFAULT_BASE_URL_SANDBOX = 'https://api-m.sandbox.paypal.com';
    public const DEFAULT_BASE_URL_LIVE = 'https://api-m.paypal.com';

    private string $clientId;
    private string $clientSecret;
    private string $baseUrl;
    private int $timeout;
    private string $accessToken;

    public function __construct(
        string $clientId = '',
        string $clientSecret = '',
        string $baseUrl = self::DEFAULT_BASE_URL_SANDBOX,
        int $timeout = 30,
        string $accessToken = ''
    ) {
        $clientId = trim($clientId);
        $clientSecret = trim($clientSecret);
        $accessToken = trim($accessToken);

        if ($accessToken === '' && ($clientId === '' || $clientSecret === '')) {
            throw new InvalidArgumentException('PayPal client credentials (client_id and client_secret) are required.');
        }
        if ($timeout < 1) {
            throw new InvalidArgumentException('The PayPal request timeout must be at least one second.');
        }

        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->baseUrl = rtrim(trim($baseUrl), '/');
        $this->timeout = $timeout;
        $this->accessToken = $accessToken;
    }

    /**
     * @param array<string, mixed> $settings
     */
    public static function fromArray(array $settings): self
    {
        $timeout = (int) ($settings['timeout'] ?? $settings['request_timeout'] ?? 30);
        if ($timeout < 1) {
            $timeout = 30;
        }

        $baseUrl = trim((string) ($settings['api_base_url'] ?? ''));
        if ($baseUrl === '') {
            $sandbox = $settings['sandbox'] ?? true;
            $baseUrl = self::isEnabled($sandbox)
                ? self::DEFAULT_BASE_URL_SANDBOX
                : self::DEFAULT_BASE_URL_LIVE;
        }

        return new self(
            (string) ($settings['client_id'] ?? ''),
            (string) ($settings['client_secret'] ?? ''),
            $baseUrl,
            $timeout,
            (string) ($settings['access_token'] ?? '')
        );
    }

    public function clientId(): string
    {
        return $this->clientId;
    }

    public function clientSecret(): string
    {
        return $this->clientSecret;
    }

    /**
     * Preset access token, if one was supplied. Empty when OAuth2 client
     * credentials should be exchanged for a token instead.
     */
    public function accessToken(): string
    {
        return $this->accessToken;
    }

    public function hasCredentials(): bool
    {
        return $this->accessToken !== ''
            || ($this->clientId !== '' && $this->clientSecret !== '');
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function timeout(): int
    {
        return $this->timeout;
    }

    public function isSandbox(): bool
    {
        return str_contains($this->baseUrl, 'sandbox');
    }

    public function url(string $path): string
    {
        return $this->baseUrl . '/' . ltrim($path, '/');
    }

    private static function isEnabled(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return preg_match('#^(1|active|enabled|on|true|yes|sandbox)$#i', trim((string) $value)) === 1;
    }
}
