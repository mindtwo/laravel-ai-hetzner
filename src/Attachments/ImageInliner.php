<?php

namespace Mindtwo\LaravelAiHetzner\Attachments;

use Illuminate\Support\Facades\Http;
use Mindtwo\LaravelAiHetzner\Exceptions\UnsupportedAttachmentException;
use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Throwable;

/**
 * Inlines external image URLs as base64 data URLs because Hetzner's Inference API
 * rejects external `image_url` links rather than fetching remote domains.
 */
class ImageInliner
{
    /**
     * @param  array<int, Message>  $messages
     */
    public function inlineMessages(array $messages, AttachmentOptions $options = new AttachmentOptions): void
    {
        foreach ($messages as $message) {
            if (! $message instanceof UserMessage) {
                continue;
            }

            $parts = [];

            foreach ($message->additionalContent as $part) {
                $parts[] = $part instanceof Image ? $this->inlineImage($part, $options) : $part;
            }

            $message->additionalContent = $parts;
        }
    }

    protected function inlineImage(Image $image, AttachmentOptions $options): Image
    {
        if (! $image->isUrl()) {
            return $image;
        }

        $url = (string) $image->url();

        if (str_starts_with($url, 'data:')) {
            return $image;
        }

        if (! $options->inlineRemoteImages) {
            throw UnsupportedAttachmentException::remoteImageUrlDisabled($url);
        }

        try {
            $response = Http::timeout(30)->get($url)->throw();
        } catch (Throwable $e) {
            throw UnsupportedAttachmentException::remoteImageDownloadFailed($url, $e->getMessage(), $e);
        }

        $body = $response->body();
        $mimeType = $this->resolveMimeType($response->header('Content-Type'), $url, $image->mimeType());

        return Image::fromRawContent($body, $mimeType);
    }

    protected function resolveMimeType(?string $contentType, string $url, ?string $fallback): string
    {
        if ($contentType !== null && $contentType !== '') {
            $clean = strtolower(trim(explode(';', $contentType)[0]));

            if (str_starts_with($clean, 'image/')) {
                return $clean;
            }
        }

        if ($fallback !== null && str_starts_with($fallback, 'image/')) {
            return $fallback;
        }

        $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

        return match ($extension) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => 'image/jpeg',
        };
    }
}
