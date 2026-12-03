<?php

namespace Mindtwo\LaravelAiHetzner\Enums;

use InvalidArgumentException;

enum ApiMode: string
{
    /** OpenAI-compatible Chat Completions endpoint (`POST /v1/chat/completions`). */
    case Chat = 'chat';

    /** OpenAI-compatible Responses endpoint (`POST /v1/responses`). */
    case Responses = 'responses';

    /** Anthropic-compatible Messages endpoint (`POST /v1/messages` with Bearer auth). */
    case Messages = 'messages';

    /**
     * Resolve an API mode from an enum instance or string alias.
     */
    public static function parse(self|string|null $mode): self
    {
        if ($mode instanceof self) {
            return $mode;
        }

        if ($mode === null || $mode === '') {
            return self::Chat;
        }

        return match (strtolower(trim($mode))) {
            'chat', 'chat_completions', 'chat/completions' => self::Chat,
            'responses', 'openai_responses' => self::Responses,
            'messages', 'anthropic', 'anthropic_messages' => self::Messages,
            default => throw new InvalidArgumentException(sprintf(
                'Invalid Hetzner API mode [%s]. Supported modes are: chat, responses, messages.',
                $mode,
            )),
        };
    }
}
