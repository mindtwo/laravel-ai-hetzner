<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Concerns;

use Illuminate\Support\Arr;
use Prism\Prism\Providers\OpenRouter\Maps\ToolChoiceMap;
use Prism\Prism\Providers\OpenRouter\Maps\ToolMap;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;

trait BuildsChatRequestOptions
{
    /**
     * Build clean OpenAI-compatible Chat Completions parameters without empty `tools` arrays.
     *
     * @param  array<string, mixed>  $additional
     * @return array<string, mixed>
     */
    protected function buildRequestOptions(TextRequest|StructuredRequest $request, array $additional = []): array
    {
        $tools = ToolMap::map($request->tools());

        return Arr::whereNotNull(array_merge(
            Arr::except($request->providerOptions() ?? [], ['api', 'attachments', 'schema', 'use_tool_calling']),
            Arr::whereNotNull([
                'temperature' => $request->temperature(),
                'top_p' => $request->topP(),
                'max_tokens' => $request->maxTokens(),
                'tools' => $tools === [] ? null : $tools,
                'tool_choice' => $tools === [] ? null : ToolChoiceMap::map($request->toolChoice()),
            ]),
            $additional,
        ));
    }
}
