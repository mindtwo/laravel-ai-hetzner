<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Handlers;

use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Arr;
use Prism\Prism\Providers\OpenAI\Handlers\Structured as OpenAiStructured;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap;
use Prism\Prism\Providers\OpenAI\Maps\ToolChoiceMap;
use Prism\Prism\Structured\Request;

/**
 * OpenAI Responses structured output handler adapted for Hetzner open-weight model IDs.
 *
 * Prism's stock StructuredModeResolver restricts `json_schema` mode to hard-coded `gpt-*`
 * names; Hetzner's GLM and Kolibri models support `json_schema` natively.
 */
class ResponsesStructured extends OpenAiStructured
{
    protected function handleAutoMode(Request $request): ClientResponse
    {
        return $this->handleStructuredMode($request);
    }

    protected function handleStructuredMode(Request $request): ClientResponse
    {
        /** @var array{type: 'json_schema', name: string, schema: array<mixed>, strict?: bool} $responseFormat */
        $responseFormat = Arr::whereNotNull([
            'type' => 'json_schema',
            'name' => $request->schema()->name(),
            'schema' => $request->schema()->toArray(),
            'strict' => $request->providerOptions('schema.strict') ?? true,
        ]);

        return $this->sendRequest($request, $responseFormat);
    }

    /**
     * @param  array{type: 'json_schema', name: string, schema: array<mixed>, strict?: bool}|array{type: 'json_object'}  $responseFormat
     */
    protected function sendRequest(Request $request, array $responseFormat): ClientResponse
    {
        $tools = $this->buildTools($request);

        /** @var ClientResponse $response */
        $response = $this->client->post(
            'responses',
            array_merge([
                'model' => $request->model(),
                'input' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
            ], Arr::whereNotNull([
                'max_output_tokens' => $request->maxTokens(),
                'temperature' => $request->temperature(),
                'top_p' => $request->topP(),
                'metadata' => $request->providerOptions('metadata'),
                'tools' => $tools === [] ? null : $tools,
                'tool_choice' => $tools === [] ? null : ToolChoiceMap::map($request->toolChoice()),
                'parallel_tool_calls' => $tools === [] ? null : ($request->providerOptions('parallel_tool_calls') ?? false),
                'previous_response_id' => $request->providerOptions('previous_response_id'),
                'truncation' => $request->providerOptions('truncation'),
                'reasoning' => $request->providerOptions('reasoning'),
                'seed' => $request->providerOptions('seed'),
                'stop' => $request->providerOptions('stop'),
                'text' => [
                    'format' => $responseFormat,
                ],
            ]))
        );

        return $response;
    }
}
