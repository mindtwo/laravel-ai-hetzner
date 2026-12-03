<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Handlers;

use Generator;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Mindtwo\LaravelAiHetzner\Prism\Concerns\BuildsChatRequestOptions;
use Mindtwo\LaravelAiHetzner\Prism\Maps\MessageMap;
use Prism\Prism\Exceptions\PrismStreamDecodeException;
use Prism\Prism\Providers\OpenRouter\Handlers\Stream as OpenRouterStream;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\Usage;
use Psr\Http\Message\StreamInterface;
use Throwable;

class ChatStream extends OpenRouterStream
{
    use BuildsChatRequestOptions;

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
        /** @var Response $response */
        $response = $this
            ->client
            ->withOptions(['stream' => true])
            ->post(
                'chat/completions',
                array_merge([
                    'stream' => true,
                    'model' => $request->model(),
                    'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
                ], $this->buildRequestOptions($request, [
                    'stream_options' => ['include_usage' => true],
                ]))
            );

        return $response;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function parseNextDataLine(StreamInterface $stream): ?array
    {
        $line = $this->readLine($stream);

        if (! str_starts_with($line, 'data:')) {
            return null;
        }

        $line = trim(substr($line, strlen('data:')));

        if ($line === '' || Str::contains($line, '[DONE]')) {
            return null;
        }

        try {
            $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            // Prism stops at a tool-call finish chunk before reading the trailing usage chunk.
            if (data_get($data, 'choices.0.finish_reason') === 'tool_calls') {
                if (($usage = $this->extractUsage($data)) !== null) {
                    $this->state->addUsage($usage);
                }

                while (! $stream->eof()) {
                    $trailing = $this->parseNextDataLine($stream);

                    if ($trailing !== null && ($usage = $this->extractUsage($trailing)) !== null) {
                        $this->state->addUsage($usage);
                    }
                }
            }

            return $data;
        } catch (Throwable $e) {
            throw new PrismStreamDecodeException('Hetzner', $e);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function extractUsage(array $data): ?Usage
    {
        $usage = data_get($data, 'usage');

        if (! is_array($usage)) {
            return null;
        }

        return new Usage(
            promptTokens: (int) data_get($usage, 'prompt_tokens', 0),
            completionTokens: (int) data_get($usage, 'completion_tokens', 0),
            cacheWriteInputTokens: (int) data_get($usage, 'prompt_tokens_details.created_cache_tokens', 0),
            cacheReadInputTokens: (int) data_get($usage, 'prompt_tokens_details.cached_tokens', 0),
            thoughtTokens: (int) data_get($usage, 'completion_tokens_details.reasoning_tokens', 0),
        );
    }
}
