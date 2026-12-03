<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Handlers;

use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Arr;
use Mindtwo\LaravelAiHetzner\Prism\Concerns\BuildsResponsesPayload;
use Prism\Prism\Providers\OpenAI\Handlers\Structured as OpenAiStructured;
use Prism\Prism\Structured\Request;

/**
 * OpenAI Responses structured output handler adapted for Hetzner open-weight model IDs.
 *
 * Prism's stock StructuredModeResolver restricts `json_schema` mode to hard-coded `gpt-*`
 * names; Hetzner's GLM and Kolibri models support `json_schema` natively.
 */
class ResponsesStructured extends OpenAiStructured
{
    use BuildsResponsesPayload;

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
        $response = $this->client->post('responses', $this->responsesPayload($request, $this->buildTools($request), $responseFormat));

        return $response;
    }
}
