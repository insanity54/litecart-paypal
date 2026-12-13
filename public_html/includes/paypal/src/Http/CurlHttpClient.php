<?php

declare(strict_types=1);

namespace LiteCartPayPal\Http;

final class CurlHttpClient implements HttpClientInterface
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
    ): Response {
        if (!function_exists('curl_init')) {
            throw new TransportException('The PHP cURL extension is required to talk to PayPal.');
        }

        $responseHeaders = [];
        $curl = curl_init();

        if ($curl === false) {
            throw new TransportException('Unable to initialise cURL.');
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                $parts = explode(':', $line, 2);

                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return $length;
            },
        ]);

        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }

        $rawBody = curl_exec($curl);
        $errno = curl_errno($curl);
        $error = curl_error($curl);
        $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        if ($rawBody === false || $errno !== 0) {
            throw new TransportException('PayPal request failed: ' . ($error !== '' ? $error : 'unknown cURL error'));
        }

        return new Response($statusCode, $responseHeaders, (string) $rawBody);
    }
}
