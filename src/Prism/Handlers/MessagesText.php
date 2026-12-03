<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Handlers;

use Mindtwo\LaravelAiHetzner\Prism\Concerns\BuildsMessagesPayload;
use Prism\Prism\Contracts\PrismRequest;
use Prism\Prism\Providers\Anthropic\Handlers\Text as AnthropicText;

class MessagesText extends AnthropicText
{
    use BuildsMessagesPayload;

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public static function buildHttpRequestPayload(PrismRequest $request): array
    {
        return self::messagesPayload($request);
    }
}
