<?php

namespace Mindtwo\LaravelAiHetzner\Attachments;

use finfo;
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
        if ($image->isFileId()) {
            throw UnsupportedAttachmentException::providerFile((string) $image->fileId());
        }

        if (! $image->isUrl()) {
            return $image;
        }

        $url = (string) $image->url();

        if (str_starts_with($url, 'data:')) {
            if (! preg_match('#^data:(image/[a-zA-Z0-9.+-]+);base64,(.+)$#s', $url, $parts)
                || ($decoded = base64_decode($parts[2], true)) === false || $decoded === '') {
                throw UnsupportedAttachmentException::invalidImageDataUrl();
            }

            return Image::fromBase64($parts[2], strtolower($parts[1]));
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
        if ($body === '') {
            throw UnsupportedAttachmentException::remoteImageDownloadFailed($url, 'Remote URL returned an empty body.');
        }

        $mimeType = $this->resolveMimeType($response->header('Content-Type'), $url, $image->hasMimeType() ? $image->mimeType() : null, $body);

        return Image::fromRawContent($body, $mimeType);
    }

    protected function resolveMimeType(?string $contentType, string $url, ?string $fallback, string $body): string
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

        $sniffed = (new finfo(FILEINFO_MIME_TYPE))->buffer($body);

        if (is_string($sniffed) && str_starts_with($sniffed, 'image/')) {
            return $sniffed;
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
