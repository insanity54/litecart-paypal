<?php

declare(strict_types=1);

namespace LiteCartPayPal\Tests\Support;

use LiteCartPayPal\Http\HttpClientInterface;
use LiteCartPayPal\Http\Response;

final class FakeHttpClient implements HttpClientInterface
{
    /** @var list<array<string, mixed>> */
    public array $requests = [];

    /** @var list<Response> */
    private array $responses = [];

    public function queue(Response $response): self
    {
        $this->responses[] = $response;

        return $this;
    }

    public function queueJson(mixed $data, int $status = 200): self
    {
        return $this->queue(new Response(
            $status,
            ['content-type' => 'application/json'],
            json_encode($data, JSON_THROW_ON_ERROR)
        ));
    }

    public function send(
        string $method,
        string $url,
        array $headers,
        ?string $body = null,
        int $timeout = 15
    ): Response {
        $this->requests[] = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
            'timeout' => $timeout,
        ];

        if ($this->responses === []) {
            return new Response(200, [], '{}');
        }

        return array_shift($this->responses);
    }
}
