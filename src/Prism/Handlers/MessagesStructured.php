<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Prism\Prism\Contracts\PrismRequest;
use Prism\Prism\Providers\Anthropic\Handlers\Structured as AnthropicStructured;
use Prism\Prism\Structured\Request as StructuredRequest;

/**
 * Anthropic Messages structured output handler for Hetzner.
 *
 * Hetzner's `/v1/messages` endpoint rejects forced named `tool_choice` (`{"type": "tool", "name": "..."}`)
 * with HTTP 400, so JSON mode strategy (`use_tool_calling: false`) is used unless explicitly overridden.
 */
class MessagesStructured extends AnthropicStructured
{
    public function __construct(PendingRequest $client, StructuredRequest $request)
    {
        $options = $request->providerOptions() ?? [];

        if (! array_key_exists('use_tool_calling', $options)) {
            $options['use_tool_calling'] = false;
            $request->withProviderOptions($options);
        }

        parent::__construct($client, $request);
    }

    /**
     * @param  StructuredRequest  $request
     * @return array<string, mixed>
     */
    #[\Override]
    public static function buildHttpRequestPayload(PrismRequest $request): array
    {
        $payload = parent::buildHttpRequestPayload($request);
        $payload['max_tokens'] = $request->maxTokens() ?? 4096;

        return $payload;
    }
}
