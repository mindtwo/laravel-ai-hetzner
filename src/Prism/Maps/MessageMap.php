<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Maps;

use BackedEnum;
use Illuminate\Support\Arr;
use Prism\Prism\Providers\OpenRouter\Maps\AudioMapper;
use Prism\Prism\Providers\OpenRouter\Maps\DocumentMapper;
use Prism\Prism\Providers\OpenRouter\Maps\ImageMapper;
use Prism\Prism\Providers\OpenRouter\Maps\MessageMap as OpenRouterMessageMap;
use Prism\Prism\Providers\OpenRouter\Maps\VideoMapper;
use Prism\Prism\ValueObjects\Media\Audio;
use Prism\Prism\ValueObjects\Media\Document;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Media\Text;
use Prism\Prism\ValueObjects\Media\Video;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/**
 * Preserves the exact interleaved order of text and media parts inside user messages
 * so rendered PDF page labels remain directly adjacent to their page images.
 */
class MessageMap extends OpenRouterMessageMap
{
    protected function mapUserMessage(UserMessage $message): void
    {
        $cacheType = $message->providerOptions('cacheType');
        $cacheControl = $cacheType ? ['type' => $cacheType instanceof BackedEnum ? $cacheType->value : $cacheType] : null;

        $parts = [];
        $text = null;

        foreach ($message->additionalContent as $part) {
            if ($part instanceof Text) {
                $text = ($text ?? '').$part->text;

                continue;
            }

            if ($text !== null && $text !== '') {
                $parts[] = $this->textPart($text, $cacheControl);
                [$text, $cacheControl] = [null, null];
            }

            $parts[] = match (true) {
                $part instanceof Image => (new ImageMapper($part))->toPayload(),
                $part instanceof Audio => (new AudioMapper($part))->toPayload(),
                $part instanceof Video => (new VideoMapper($part))->toPayload(),
                $part instanceof Document => (new DocumentMapper($part))->toPayload(),
                default => null,
            };
        }

        if ($text !== null && ($text !== '' || $parts === [])) {
            $parts[] = $this->textPart($text, $cacheControl);
        }

        $this->mappedMessages[] = [
            'role' => 'user',
            'content' => array_values(array_filter($parts)),
        ];
    }

    /**
     * @param  array{type: mixed}|null  $cacheControl
     * @return array<string, mixed>
     */
    protected function textPart(string $text, ?array $cacheControl): array
    {
        return Arr::whereNotNull(['type' => 'text', 'text' => $text, 'cache_control' => $cacheControl]);
    }
}
