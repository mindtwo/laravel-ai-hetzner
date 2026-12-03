<?php

namespace Mindtwo\LaravelAiHetzner\Client;

/**
 * Result of Hetzner's `POST /v1/messages/count_tokens` endpoint.
 */
final readonly class TokenCount
{
    public function __construct(
        public int $inputTokens,
        public int $contextWindow,
        public string $model,
    ) {}

    /**
     * Remaining tokens available in the model's context window after this input.
     */
    public function remaining(): int
    {
        return max(0, $this->contextWindow - $this->inputTokens);
    }

    /**
     * Determine whether the input plus `$reserve` output tokens fit inside the context window.
     */
    public function fits(int $reserve = 0): bool
    {
        return $this->inputTokens + $reserve <= $this->contextWindow;
    }
}
