<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Handlers;

use Illuminate\Http\Client\Response;
use Mindtwo\LaravelAiHetzner\Prism\Concerns\BuildsChatRequestOptions;
use Mindtwo\LaravelAiHetzner\Prism\Concerns\ExtractsChatUsage;
use Mindtwo\LaravelAiHetzner\Prism\Maps\MessageMap;
use Mindtwo\LaravelAiHetzner\Support\ApiError;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\OpenRouter\Handlers\Structured as OpenRouterStructured;
use Prism\Prism\Providers\OpenRouter\Maps\ToolCallMap;
use Prism\Prism\Structured\Request;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Structured\Step;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\ToolResult;

class ChatStructured extends OpenRouterStructured
{
    use BuildsChatRequestOptions;
    use ExtractsChatUsage;

    public function handle(Request $request): StructuredResponse
    {
        $data = $this->sendRequest($request);

        $this->validateResponse($data);

        return match ($this->mapFinishReason($data)) {
            FinishReason::ToolCalls => $this->handleToolCalls($data, $request),
            FinishReason::Stop, FinishReason::Length => $this->handleStop($data, $request),
            default => throw new PrismException(sprintf(
                'Hetzner: unknown finish reason [%s]',
                (string) data_get($data, 'choices.0.finish_reason', 'unknown'),
            )),
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function sendRequest(Request $request): array
    {
        $defaultResponseFormat = [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => $request->schema()->name(),
                'strict' => $request->providerOptions('schema.strict') ?? true,
                'schema' => $request->schema()->toArray(),
            ],
        ];

        $options = $this->buildRequestOptions($request);
        unset($options['schema']);
        $options['response_format'] ??= $defaultResponseFormat;

        /** @var Response $response */
        $response = $this->client->post(
            'chat/completions',
            array_merge([
                'model' => $request->model(),
                'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
            ], $options)
        );

        return $response->json() ?? [];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function validateResponse(array $data): void
    {
        if (isset($data['error'])) {
            throw new PrismException('Hetzner Error: '.ApiError::message($data));
        }

        if ($data === []) {
            throw PrismException::providerResponseError('Hetzner Error: Empty response');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleToolCalls(array $data, Request $request): StructuredResponse
    {
        $toolCalls = ToolCallMap::map(data_get($data, 'choices.0.message.tool_calls', []));

        $toolResults = $this->callTools($request->tools(), $toolCalls);

        $this->addStep($data, $request, $toolResults);

        $request = $request->addMessage(new AssistantMessage(
            data_get($data, 'choices.0.message.content') ?? '',
            $toolCalls,
            []
        ));
        $request = $request->addMessage(new ToolResultMessage($toolResults));
        $request->resetToolChoice();

        if ($this->shouldContinue($request)) {
            return $this->handle($request);
        }

        return $this->responseBuilder->toResponse();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, ToolResult>  $toolResults
     */
    protected function addStep(array $data, Request $request, array $toolResults = []): void
    {
        $this->responseBuilder->addStep(new Step(
            text: data_get($data, 'choices.0.message.content') ?? '',
            finishReason: $this->mapFinishReason($data),
            usage: $this->extractChatUsage($data),
            meta: new Meta(
                id: (string) data_get($data, 'id', ''),
                model: (string) data_get($data, 'model', $request->model()),
            ),
            messages: $request->messages(),
            systemPrompts: $request->systemPrompts(),
            additionalContent: $this->extractChatAdditionalContent($data),
            toolCalls: ToolCallMap::map(data_get($data, 'choices.0.message.tool_calls', [])),
            providerToolCalls: [],
            toolResults: $toolResults,
            raw: $data,
        ));
    }
}
