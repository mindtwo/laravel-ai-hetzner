<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Handlers;

use Generator;
use Illuminate\Http\Client\Response;
use Mindtwo\LaravelAiHetzner\Prism\Concerns\BuildsResponsesPayload;
use Prism\Prism\Providers\OpenAI\Handlers\Stream as OpenAiStream;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Text\Request;

class ResponsesStream extends OpenAiStream
{
    use BuildsResponsesPayload;

    /**
     * @return Generator<StreamEvent>
     */
    public function handle(Request $request): Generator
    {
        $response = $this->sendRequest($request);

        foreach ($this->processStream($response, $request) as $event) {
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
        $response = $this->client->withOptions(['stream' => true])->post('responses', $this->responsesPayload($request, $this->buildTools($request), stream: true));

        return $response;
    }
}
