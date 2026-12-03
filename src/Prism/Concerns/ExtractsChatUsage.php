<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Concerns;

use Prism\Prism\ValueObjects\Usage;

trait ExtractsChatUsage
{
    /**
     * Extract token usage including Hetzner's prompt cache creation/read and reasoning token counts.
     *
     * @param  array<string, mixed>  $data
     */
    protected function extractChatUsage(array $data): Usage
    {
        return new Usage(
            promptTokens: (int) data_get($data, 'usage.prompt_tokens', 0),
            completionTokens: (int) data_get($data, 'usage.completion_tokens', 0),
            cacheWriteInputTokens: (int) data_get($data, 'usage.prompt_tokens_details.created_cache_tokens', 0),
            cacheReadInputTokens: (int) data_get($data, 'usage.prompt_tokens_details.cached_tokens', 0),
            thoughtTokens: (int) data_get($data, 'usage.completion_tokens_details.reasoning_tokens', 0),
        );
    }

    /**
     * Extract additional response metadata such as Hetzner's `choices[0].message.reasoning` field.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function extractChatAdditionalContent(array $data): array
    {
        $reasoning = data_get($data, 'choices.0.message.reasoning');

        if (is_string($reasoning) && $reasoning !== '') {
            return ['reasoning' => $reasoning];
        }

        return [];
    }
}
