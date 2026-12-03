<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Mindtwo\LaravelAiHetzner\Prism\Concerns\BuildsMessagesPayload;
use Prism\Prism\Contracts\PrismRequest;
use Prism\Prism\Providers\Anthropic\Handlers\Structured as AnthropicStructured;
use Prism\Prism\Providers\Anthropic\Handlers\StructuredStrategies\JsonModeStructuredStrategy;
use Prism\Prism\Providers\Anthropic\Handlers\StructuredStrategies\ToolStructuredStrategy;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\ResponseBuilder;

/**
 * Anthropic Messages structured output handler for Hetzner.
 *
 * Hetzner's `/v1/messages` endpoint rejects forced named `tool_choice` (`{"type": "tool", "name": "..."}`)
 * with HTTP 400, so JSON mode strategy (`use_tool_calling: false`) is used unless explicitly overridden.
 */
class MessagesStructured extends AnthropicStructured
{
    use BuildsMessagesPayload;

    public function __construct(protected PendingRequest $client, protected StructuredRequest $request)
    {
        $options = $request->providerOptions() ?? [];

        if (! array_key_exists('use_tool_calling', $options)) {
            $options['use_tool_calling'] = false;
            $request->withProviderOptions($options);
        }

        $this->responseBuilder = new ResponseBuilder;
        $this->strategy = $options['use_tool_calling']
            ? new ToolStructuredStrategy($request)
            : new JsonModeStructuredStrategy($request);
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public static function buildHttpRequestPayload(PrismRequest $request): array
    {
        $payload = self::messagesPayload($request);
        $strategy = $request->providerOptions('use_tool_calling')
            ? new ToolStructuredStrategy($request)
            : new JsonModeStructuredStrategy($request);

        return $strategy->mutatePayload($payload);
    }
}
