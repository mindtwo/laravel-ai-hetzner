<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Handlers;

use Generator;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Prism\Prism\Providers\Anthropic\Handlers\Stream as AnthropicStream;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Text\Request;

class MessagesStream extends AnthropicStream
{
    /**
     * @return Generator<StreamEvent>
     */
    public function handle(Request $request): Generator
    {
        foreach (parent::handle($request) as $event) {
            if ($event instanceof StreamStartEvent) {
                yield new StreamStartEvent(
                    id: $event->id,
                    timestamp: $event->timestamp,
                    model: $event->model,
                    provider: 'hetzner',
                    metadata: $event->metadata,
                );

                continue;
            }

            yield $event;
        }
    }

    protected function sendRequest(Request $request): Response
    {
        /** @var Response $response */
        $response = $this->client
            ->withOptions(['stream' => true])
            ->post('messages', Arr::whereNotNull([
                'stream' => true,
                ...MessagesText::buildHttpRequestPayload($request),
            ]));

        return $response;
    }
}
