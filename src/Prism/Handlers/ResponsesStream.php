<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Handlers;

use Generator;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Prism\Prism\Providers\OpenAI\Handlers\Stream as OpenAiStream;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap;
use Prism\Prism\Providers\OpenAI\Maps\ToolChoiceMap;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Text\Request;

class ResponsesStream extends OpenAiStream
{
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
        $tools = $this->buildTools($request);

        /** @var Response $response */
        $response = $this
            ->client
            ->withOptions(['stream' => true])
            ->post(
                'responses',
                array_merge([
                    'stream' => true,
                    'model' => $request->model(),
                    'input' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
                ], Arr::whereNotNull([
                    'max_output_tokens' => $request->maxTokens(),
                    'temperature' => $request->temperature(),
                    'top_p' => $request->topP(),
                    'metadata' => $request->providerOptions('metadata'),
                    'tools' => $tools === [] ? null : $tools,
                    'tool_choice' => $tools === [] ? null : ToolChoiceMap::map($request->toolChoice()),
                    'parallel_tool_calls' => $request->providerOptions('parallel_tool_calls'),
                    'previous_response_id' => $request->providerOptions('previous_response_id'),
                    'text' => $request->providerOptions('text_verbosity') ? [
                        'verbosity' => $request->providerOptions('text_verbosity'),
                    ] : null,
                    'truncation' => $request->providerOptions('truncation'),
                    'reasoning' => $request->providerOptions('reasoning'),
                    'seed' => $request->providerOptions('seed'),
                    'stop' => $request->providerOptions('stop'),
                ]))
            );

        return $response;
    }
}
