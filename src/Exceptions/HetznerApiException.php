<?php

namespace Mindtwo\LaravelAiHetzner\Exceptions;

use Laravel\Ai\Exceptions\AiException;
use Throwable;

class HetznerApiException extends AiException
{
    public static function missingToken(string $connection): self
    {
        return new self(sprintf(
            'No Hetzner Inference Token configured for AI provider [%s]. Set HETZNER_AI_API_KEY (or HETZNER_INFERENCE_TOKEN) in your environment.',
            $connection,
        ));
    }

    public static function requestFailed(string $connection, string $endpoint, int $status, string $message, ?Throwable $previous = null): self
    {
        $hint = match (true) {
            $status === 401 => ' Verify your Hetzner Inference Token (Authorization: Bearer) and ensure the requested model is enabled.',
            $status === 413 => ' Hetzner enforces a 32 MiB maximum request payload size.',
            $status === 429 => ' Your Inference Token reached its per-minute rate limit (default 100 RPM) or its monthly € consumption cap in the Hetzner Console.',
            $status === 504 => ' Request exceeded Hetzner\'s 300-second gateway timeout.',
            default => '',
        };

        return new self(sprintf(
            'Hetzner AI connection [%s] failed on %s (%d): %s.%s',
            $connection,
            $endpoint,
            $status,
            rtrim($message, '.'),
            $hint,
        ), $status, $previous);
    }

    public static function unreachable(string $connection, string $endpoint, Throwable $previous): self
    {
        return new self(sprintf(
            'Hetzner AI connection [%s] could not reach %s: %s',
            $connection,
            $endpoint,
            $previous->getMessage(),
        ), previous: $previous);
    }

    public static function contextWindowUnknown(string $connection, string $model): self
    {
        return new self(sprintf('Hetzner model [%s] is served on connection [%s], but its context window is unknown. Configure models.context_windows for this model.', $model, $connection));
    }

    /**
     * @param  list<string>  $available
     */
    public static function modelNotAvailable(string $connection, string $model, array $available): self
    {
        return new self(sprintf(
            'Hetzner AI connection [%s] does not currently serve model [%s]. Available models: %s.',
            $connection,
            $model ?: '(none)',
            $available === [] ? 'none' : implode(', ', $available),
        ));
    }

    public static function unknownConnection(string $connection): self
    {
        return new self(sprintf(
            'AI provider [%s] is not configured with the "hetzner" driver. Define ai.providers.%s with \'driver\' => \'hetzner\'.',
            $connection,
            $connection,
        ));
    }
}
