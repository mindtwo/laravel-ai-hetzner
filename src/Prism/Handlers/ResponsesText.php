<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Handlers;

use Illuminate\Http\Client\Response as ClientResponse;
use Mindtwo\LaravelAiHetzner\Prism\Concerns\BuildsResponsesPayload;
use Prism\Prism\Providers\OpenAI\Handlers\Text as OpenAiText;
use Prism\Prism\Text\Request;

class ResponsesText extends OpenAiText
{
    use BuildsResponsesPayload;

    protected function sendRequest(Request $request): ClientResponse
    {
        $response = $this->client->post('responses', $this->responsesPayload($request, $this->buildTools($request)));

        return $response;
    }
}
