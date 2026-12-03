<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Handlers;

use Prism\Prism\Contracts\PrismRequest;
use Prism\Prism\Providers\Anthropic\Handlers\Text as AnthropicText;
use Prism\Prism\Text\Request as TextRequest;

class MessagesText extends AnthropicText
{
    /**
     * @param  TextRequest  $request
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
