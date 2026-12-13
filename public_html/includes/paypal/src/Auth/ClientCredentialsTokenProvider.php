<?php

declare(strict_types=1);

namespace LiteCartPayPal\Auth;

use Closure;
use LiteCartPayPal\Config;
use LiteCartPayPal\Http\HttpClientInterface;
use LiteCartPayPal\PayPalException;

/**
 * Exchanges PayPal client credentials for an OAuth2 access token
 * (`POST /v1/oauth2/token`, `grant_type=client_credentials`) and caches
 * it in memory until shortly before it expires. Tokens live for the
 * duration of a single PHP request, which is all a checkout redirect
 * or a return/verify request needs.
 */
final class ClientCredentialsTokenProvider implements TokenProviderInterface
{
    private ?string $cachedToken = null;
    private int $expiresAt = 0;

    /** @var Closure(): int */
    private Closure $clock;

    /**
     * @param null|callable(): int $clock Returns the current unix timestamp.
     */
    public function __construct(
        private readonly Config $config,
        private readonly HttpClientInterface $http,
        ?callable $clock = null
    ) {
        $this->clock = $clock !== null
            ? Closure::fromCallable($clock)
            : static fn (): int => time();
    }

    public function getAccessToken(): string
    {
        $preset = $this->config->accessToken();
        if ($preset !== '') {
            return $preset;
        }

        $now = ($this->clock)();
        if ($this->cachedToken !== null && $this->cachedToken !== '' && $now < $this->expiresAt - 60) {
            return $this->cachedToken;
        }

        $response = $this->http->send(
            'POST',
            $this->config->url('/v1/oauth2/token'),
            [
                'Authorization' => 'Basic ' . base64_encode($this->config->clientId() . ':' . $this->config->clientSecret()),
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Accept' => 'application/json',
            ],
            'grant_type=client_credentials',
            $this->config->timeout()
        );

        if (!$response->isSuccess()) {
            throw PayPalException::fromResponse($response);
        }

        $data = $response->json();
        $token = isset($data['access_token']) && is_string($data['access_token'])
            ? trim($data['access_token'])
            : '';

        if ($token === '') {
            throw new PayPalException(
                'PayPal authentication failed: no access_token in response.',
                $response->statusCode,
                $response->body !== '' ? $response->body : null
            );
        }

        $expiresIn = isset($data['expires_in']) && is_numeric($data['expires_in'])
            ? (int) $data['expires_in']
            : 32400;

        $this->cachedToken = $token;
        $this->expiresAt = $now + max(0, $expiresIn);

        return $token;
    }
}
