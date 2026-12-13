<?php

declare(strict_types=1);

namespace LiteCartPayPal\Http;

interface HttpClientInterface
{
    /**
     * @param array<string, string> $headers
     */
    public function send(
        string $method,
        string $url,
        array $headers,
        ?string $body = null,
        int $timeout = 15
    ): Response;
}
