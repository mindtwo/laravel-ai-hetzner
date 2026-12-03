<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Concerns;

use Illuminate\Support\Arr;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap;
use Prism\Prism\Providers\OpenAI\Maps\ToolChoiceMap;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;

trait BuildsResponsesPayload
{
    protected function responsesPayload(TextRequest|StructuredRequest $request, array $tools, ?array $format = null, bool $stream = false): array
    {
        $options = $request->providerOptions() ?? [];
        $text = $options['text'] ?? [];

        if (isset($options['text_verbosity'])) {
            $text['verbosity'] = $options['text_verbosity'];
        }

        if ($format !== null || isset($options['response_format'])) {
            $text['format'] = $format ?? $options['response_format'];
        }

        return array_merge(
            Arr::except($options, ['api', 'attachments', 'schema', 'use_tool_calling', 'max_tokens', 'response_format', 'text_verbosity', 'tools', 'tool_choice']),
            Arr::whereNotNull([
                'stream' => $stream ?: null,
                'model' => $request->model(),
                'input' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
                'max_output_tokens' => $request->maxTokens() ?? $options['max_output_tokens'] ?? $options['max_tokens'] ?? null,
                'temperature' => $request->temperature() ?? $options['temperature'] ?? null,
                'top_p' => $request->topP() ?? $options['top_p'] ?? null,
                'tools' => $tools ?: null,
                'tool_choice' => $tools ? ToolChoiceMap::map($request->toolChoice()) : null,
                'text' => $text ?: null,
            ]),
        );
    }
}
