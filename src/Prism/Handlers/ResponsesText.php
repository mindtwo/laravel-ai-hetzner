<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Handlers;

use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Arr;
use Prism\Prism\Providers\OpenAI\Handlers\Text as OpenAiText;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap;
use Prism\Prism\Providers\OpenAI\Maps\ToolChoiceMap;
use Prism\Prism\Text\Request;

class ResponsesText extends OpenAiText
{
    protected function sendRequest(Request $request): ClientResponse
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
