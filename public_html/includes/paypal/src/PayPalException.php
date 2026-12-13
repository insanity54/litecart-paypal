<?php

declare(strict_types=1);

namespace LiteCartPayPal;

use LiteCartPayPal\Http\Response;
use RuntimeException;

/**
 * Exception raised for PayPal transport and API errors.
 *
 * PayPal error responses have the shape
 * `{name, message, debug_id, details: [{issue, field, description}]}`,
 * which {@see fromResponse()} renders into a readable message while keeping
 * the HTTP status and raw body available for logging.
 */
class PayPalException extends RuntimeException
{
    private ?int $statusCode;
    private ?string $responseBody;

    public function __construct(string $message, ?int $statusCode = null, ?string $responseBody = null)
    {
        parent::__construct($message);
        $this->statusCode = $statusCode;
        $this->responseBody = $responseBody;
    }

    public static function fromResponse(Response $response): self
    {
        $data = $response->json();
        $message = null;

        $name = isset($data['name']) && is_string($data['name']) ? trim($data['name']) : '';
        $apiMessage = isset($data['message']) && is_string($data['message']) ? trim($data['message']) : '';

        if ($apiMessage !== '') {
            $message = $apiMessage;
        }

        // OAuth2 token endpoint error shape: {error, error_description}.
        if (isset($data['error_description']) && is_string($data['error_description']) && trim($data['error_description']) !== '') {
            $message = trim($data['error_description']);
            if (isset($data['error']) && is_string($data['error']) && trim($data['error']) !== '') {
                $name = $name !== '' ? $name : trim($data['error']);
            }
        }

        if (isset($data['details']) && is_array($data['details'])) {
            $descriptions = [];
            foreach ($data['details'] as $detail) {
                if (!is_array($detail)) {
                    continue;
                }
                $description = isset($detail['description']) && is_string($detail['description'])
                    ? trim($detail['description'])
                    : '';
                if ($description !== '') {
                    $descriptions[] = $description;
                }
            }
            if ($descriptions !== []) {
                $message = ($message !== null && $message !== '' ? $message . ': ' : '')
                    . implode('; ', $descriptions);
            }
        }

        if ($message === null || trim($message) === '') {
            $message = 'PayPal API request failed.';
        }

        if ($name !== '') {
            $message = $name . ': ' . $message;
        }

        $debugId = isset($data['debug_id']) && is_string($data['debug_id']) ? trim($data['debug_id']) : '';
        if ($debugId !== '') {
            $message .= ' (debug_id: ' . $debugId . ')';
        }

        return new self(
            'PayPal HTTP ' . $response->statusCode . ': ' . $message,
            $response->statusCode,
            $response->body !== '' ? $response->body : null
        );
    }

    public function statusCode(): ?int
    {
        return $this->statusCode;
    }

    public function responseBody(): ?string
    {
        return $this->responseBody;
    }
}
