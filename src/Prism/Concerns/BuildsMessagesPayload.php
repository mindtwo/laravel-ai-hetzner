<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Concerns;

use Illuminate\Support\Arr;
use Prism\Prism\Providers\Anthropic\Maps\MessageMap;
use Prism\Prism\Providers\Anthropic\Maps\ToolChoiceMap;
use Prism\Prism\Providers\Anthropic\Maps\ToolMap;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;

trait BuildsMessagesPayload
{
    protected static function messagesPayload(TextRequest|StructuredRequest $request): array
    {
        $options = $request->providerOptions() ?? [];
        $thinking = $options['thinking'] ?? null;
        $budget = is_array($thinking) && ($thinking['enabled'] ?? false) ? (int) ($thinking['budgetTokens'] ?? 1024) : 0;
        $maxTokens = $request->maxTokens() ?? $options['max_tokens'] ?? ($budget > 0 ? max(4096, $budget + 1024) : 4096);

        // Preserve an explicit output limit by clamping the thinking budget inside it.
        if ($budget > 0) {
            if ($maxTokens <= 1024) {
                throw new \InvalidArgumentException('Messages thinking requires max_tokens greater than 1024; disable reasoning or raise the limit.');
            }
            $budget = min($budget, $maxTokens - 1);
        }

        $tools = ToolMap::map($request->tools());

        return array_merge(
            Arr::except($options, ['api', 'attachments', 'schema', 'use_tool_calling', 'thinking', 'tools', 'tool_choice', 'stop', 'response_format']),
            Arr::whereNotNull([
                'model' => $request->model(),
                'system' => MessageMap::mapSystemMessages($request->systemPrompts()) ?: null,
                'messages' => MessageMap::map($request->messages(), $options),
                'max_tokens' => $maxTokens,
                'temperature' => $request->temperature() ?? $options['temperature'] ?? null,
                'top_p' => $request->topP() ?? $options['top_p'] ?? null,
                'thinking' => $thinking === null ? null : ($budget > 0 ? ['type' => 'enabled', 'budget_tokens' => $budget] : ['type' => 'disabled']),
                'stop_sequences' => $options['stop_sequences'] ?? $options['stop'] ?? null,
                'tools' => $tools ?: null,
                'tool_choice' => $tools ? ToolChoiceMap::map($request->toolChoice()) : null,
            ]),
        );
    }
}
