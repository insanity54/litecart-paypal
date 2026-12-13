<?php

declare(strict_types=1);

namespace LiteCartPayPal\Tests;

use InvalidArgumentException;
use LiteCartPayPal\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testItBuildsFromLiteCartSettings(): void
    {
        $config = Config::fromArray([
            'client_id' => 'client_abc',
            'client_secret' => 'secret_xyz',
            'sandbox' => '0',
            'timeout' => '9',
        ]);

        self::assertSame('client_abc', $config->clientId());
        self::assertSame('secret_xyz', $config->clientSecret());
        self::assertSame(Config::DEFAULT_BASE_URL_LIVE, $config->baseUrl());
        self::assertFalse($config->isSandbox());
        self::assertSame(9, $config->timeout());
        self::assertTrue($config->hasCredentials());
    }

    public function testSandboxSettingSelectsSandboxBaseUrl(): void
    {
        $config = Config::fromArray([
            'client_id' => 'client_abc',
            'client_secret' => 'secret_xyz',
            'sandbox' => '1',
        ]);

        self::assertSame(Config::DEFAULT_BASE_URL_SANDBOX, $config->baseUrl());
        self::assertTrue($config->isSandbox());
    }

    public function testItRequiresCredentialsOrPresetToken(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Config('', '');
    }

    public function testPresetAccessTokenAllowsMissingClientCredentials(): void
    {
        $config = new Config('', '', Config::DEFAULT_BASE_URL_SANDBOX, 30, 'preset_token');

        self::assertSame('preset_token', $config->accessToken());
        self::assertTrue($config->hasCredentials());
    }

    public function testBlankOptionalSettingsFallBackToDefaults(): void
    {
        $config = Config::fromArray([
            'client_id' => 'client_abc',
            'client_secret' => 'secret_xyz',
        ]);

        self::assertSame(Config::DEFAULT_BASE_URL_SANDBOX, $config->baseUrl());
        self::assertSame(30, $config->timeout());
    }

    public function testExplicitBaseUrlWinsOverSandboxToggle(): void
    {
        $config = Config::fromArray([
            'client_id' => 'client_abc',
            'client_secret' => 'secret_xyz',
            'sandbox' => '1',
            'api_base_url' => 'https://api.example.test/',
        ]);

        self::assertSame('https://api.example.test', $config->baseUrl());
        self::assertSame('https://api.example.test/v2/checkout/orders', $config->url('/v2/checkout/orders'));
    }
}
