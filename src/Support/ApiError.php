<?php

namespace Mindtwo\LaravelAiHetzner\Support;

use Illuminate\Http\Client\Response;

class ApiError
{
    public static function message(array $payload, string $fallback = 'Unknown error'): string
    {
        $message = data_get($payload, 'error.message') ?? $payload['message'] ?? $payload['error'] ?? null;

        if (is_array($message)) {
            $message = implode(', ', array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : (json_encode($value) ?: ''), $message));
        }

        return is_string($message) && trim($message) !== '' ? trim($message) : $fallback;
    }

    public static function fromResponse(Response $response): string
    {
        $payload = $response->json();
        $fallback = trim($response->body()) ?: ($response->reason() ?: 'Unknown error');

        return is_array($payload) ? self::message($payload, $fallback) : $fallback;
    }
}
