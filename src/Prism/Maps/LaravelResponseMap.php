<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Maps;

use Laravel\Ai\Contracts\Providers\Provider;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\ToolCall as PrismToolCall;
use Prism\Prism\ValueObjects\Usage;

class LaravelResponseMap
{
    public static function toStepResponse(TextResponse|StructuredResponse $response, Provider $provider): StepResponse
    {
        return new StepResponse(
            text: $response->text,
            toolCalls: array_map(self::toolCall(...), $response->toolCalls),
            finishReason: $response->toolCalls ? FinishReason::ToolCalls : self::finishReason($response->finishReason->value),
            usage: self::usage($response->usage),
            meta: new Meta($provider->name(), $response->meta->model),
            structured: $response instanceof StructuredResponse ? $response->structured : null,
            reasoning: (string) ($response->additionalContent['reasoning'] ?? $response->additionalContent['thinking'] ?? ''),
        );
    }

    public static function toolCall(PrismToolCall $toolCall): ToolCall
    {
        return new ToolCall(
            $toolCall->id,
            $toolCall->name,
            $toolCall->arguments(),
            $toolCall->resultId,
            $toolCall->reasoningId,
            $toolCall->reasoningSummary,
        );
    }

    public static function finishReason(string $reason): FinishReason
    {
        return match ($reason) {
            'tool-calls' => FinishReason::ToolCalls,
            'content-filter' => FinishReason::ContentFilter,
            default => FinishReason::tryFrom($reason) ?? FinishReason::Unknown,
        };
    }

    public static function usage(?Usage $usage): TextUsage
    {
        return new TextUsage(
            inputTokens: $usage === null ? 0 : $usage->promptTokens,
            outputTokens: $usage === null ? 0 : $usage->completionTokens,
            cacheReadInputTokens: $usage?->cacheReadInputTokens,
            cacheWriteInputTokens: $usage?->cacheWriteInputTokens,
            reasoningTokens: $usage?->thoughtTokens,
        );
    }
}
