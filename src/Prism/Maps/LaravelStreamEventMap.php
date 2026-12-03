<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Maps;

use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\ProviderToolEvent as LaravelProviderToolEvent;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\ReasoningEnd;
use Laravel\Ai\Streaming\Events\ReasoningStart;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\StreamEvent as LaravelStreamEvent;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\TextEnd;
use Laravel\Ai\Streaming\Events\TextStart;
use Laravel\Ai\Streaming\Events\ToolCall;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\ProviderToolEvent as ProviderToolStreamEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\TextStartEvent;
use Prism\Prism\Streaming\Events\ThinkingCompleteEvent;
use Prism\Prism\Streaming\Events\ThinkingEvent;
use Prism\Prism\Streaming\Events\ThinkingStartEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;

class LaravelStreamEventMap
{
    /**
     * Convert a Prism stream event to a Laravel AI SDK stream event.
     */
    public static function toLaravelStreamEvent(string $invocationId, StreamEvent $event, string $provider, string $model, bool $uncachedInput = false): ?LaravelStreamEvent
    {
        $id = strtolower($event->id);

        return tap(match (true) {
            $event instanceof StreamStartEvent => new StreamStart($id, $provider, $model, $event->timestamp, $event->metadata),
            $event instanceof TextStartEvent => new TextStart($id, strtolower($event->messageId), $event->timestamp),
            $event instanceof TextDeltaEvent => new TextDelta($id, strtolower($event->messageId), $event->delta, $event->timestamp),
            $event instanceof TextCompleteEvent => new TextEnd($id, strtolower($event->messageId), $event->timestamp),
            $event instanceof ThinkingStartEvent => new ReasoningStart($id, strtolower($event->reasoningId), $event->timestamp),
            $event instanceof ThinkingEvent => new ReasoningDelta($id, strtolower($event->reasoningId), $event->delta, $event->timestamp, $event->summary),
            $event instanceof ThinkingCompleteEvent => new ReasoningEnd($id, strtolower($event->reasoningId), $event->timestamp, $event->summary ?? null),
            $event instanceof ToolCallEvent => static::toToolCallEvent($event),
            $event instanceof ProviderToolStreamEvent => static::toProviderToolEvent($event, $provider),
            $event instanceof StreamEndEvent => static::toStreamEndEvent($event, $uncachedInput),
            $event instanceof ErrorEvent => new Error($event->id, $event->errorType, $event->message, $event->recoverable, $event->timestamp, $event->metadata),
            default => null
        }, function ($event) use ($invocationId) {
            $event?->withInvocationId($invocationId);
        });
    }

    /**
     * Convert the given event to a tool call event.
     */
    protected static function toToolCallEvent(ToolCallEvent $event): ToolCall
    {
        return new ToolCall(
            strtolower($event->id),
            LaravelResponseMap::toolCall($event->toolCall),
            $event->timestamp,
        );
    }

    /**
     * Convert the given event to a tool result event.
     */
    protected static function toProviderToolEvent(ProviderToolStreamEvent $event, string $provider): LaravelProviderToolEvent
    {
        return new LaravelProviderToolEvent(
            strtolower($event->id),
            $event->itemId,
            $event->toolType,
            $event->data,
            $event->status,
            $event->timestamp,
            $provider,
        );
    }

    /**
     * Convert the given event to a stream end event.
     */
    protected static function toStreamEndEvent(StreamEndEvent $event, bool $uncachedInput): StreamEnd
    {
        return new StreamEnd(
            strtolower($event->id),
            $event->finishReason->value,
            LaravelResponseMap::usage($event->usage, $uncachedInput),
            $event->timestamp,
        );
    }
}
