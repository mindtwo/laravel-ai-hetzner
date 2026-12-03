<?php

namespace Mindtwo\LaravelAiHetzner\Exceptions;

use Laravel\Ai\Exceptions\AiException;
use Throwable;

/**
 * Thrown pre-flight when an attachment cannot be sent to the Hetzner Inference API.
 *
 * Extends AiException directly (non-failoverable) so sensitive EU-only documents are
 * never silently failed over to a non-EU cloud provider behind your back.
 */
class UnsupportedAttachmentException extends AiException
{
    public static function remoteImageUrlDisabled(string $url): self
    {
        return new self(sprintf(
            'Hetzner Inference API does not fetch external image URLs [%s]; images must be sent as base64 data URLs. '
            .'Enable "attachments.inline_remote_images" or attach local/base64 image content via Image::fromPath() / Image::fromBase64().',
            $url,
        ));
    }

    public static function remoteImageDownloadFailed(string $url, string $reason, ?Throwable $previous = null): self
    {
        return new self(sprintf(
            'Failed to download remote image [%s] for base64 inlining required by Hetzner Inference API: %s',
            $url,
            $reason,
        ), previous: $previous);
    }

    public static function invalidImageDataUrl(): self
    {
        return new self('Invalid image data URL: attach non-empty base64-encoded image content with an image MIME type.');
    }

    public static function remoteDocumentDownloadFailed(string $url, Throwable $previous): self
    {
        return new self(sprintf('Failed to download remote document [%s]: %s', $url, $previous->getMessage()), previous: $previous);
    }

    public static function payloadTooLarge(int $bytes, int $maxBytes): self
    {
        return new self(sprintf(
            'Attachment payload size (%.2f MiB) exceeds Hetzner\'s %.2f MiB request limit (HTTP 413). '
            .'Lower attachments.dpi / attachments.max_pages, or use attachments.pdf "text" mode.',
            $bytes / (1024 * 1024),
            $maxBytes / (1024 * 1024),
        ));
    }

    public static function pdfParserMissing(string $filename): self
    {
        return new self(sprintf(
            'Cannot extract text from PDF [%s]: install smalot/pdfparser (composer require smalot/pdfparser) '
            .'or switch attachments.pdf to "images" for vision models such as zai-org/GLM-5.3-Flash.',
            $filename,
        ));
    }

    public static function noTextLayer(string $filename): self
    {
        return new self(sprintf(
            'PDF [%s] contains no extractable text layer (likely a scan). '
            .'Set attachments.pdf to "images" or "both" and use a vision-capable model such as zai-org/GLM-5.3-Flash.',
            $filename,
        ));
    }

    public static function unreadablePdf(string $filename, Throwable $previous): self
    {
        return new self(sprintf(
            'PDF [%s] could not be parsed (%s). Encrypted, password-protected, or corrupted PDFs are not supported.',
            $filename,
            $previous->getMessage(),
        ), previous: $previous);
    }

    public static function unsupportedType(string $filename, string $mimeType): self
    {
        return new self(sprintf(
            'Document [%s] of type [%s] cannot be sent directly to Hetzner Inference API. '
            .'Supported document formats are text/* (plain, Markdown, CSV, JSON, XML, YAML) and PDF. '
            .'Convert binary office formats (DOCX, XLSX) to Markdown or text first.',
            $filename,
            $mimeType,
        ));
    }

    public static function providerFile(string $fileId): self
    {
        return new self(sprintf(
            'Attachment [%s] references a remote provider file ID. Hetzner Inference API has zero data retention and no file storage; attach the file content instead.',
            $fileId,
        ));
    }

    public static function tooManyPages(string $filename, int $maxPages): self
    {
        return new self(sprintf(
            'PDF [%s] exceeds the %d-page limit (attachments.max_pages) for page image rendering. '
            .'Increase max_pages, split the document, or use attachments.pdf "text" mode.',
            $filename,
            $maxPages,
        ));
    }

    public static function noRenderer(string $filename, string $renderer): self
    {
        return new self(sprintf(
            'Cannot render PDF [%s] to page images: no renderer available (attachments.renderer = %s). '
            .'Install poppler (brew install poppler / apt install poppler-utils) for pdftoppm, or ext-imagick with Ghostscript.',
            $filename,
            $renderer,
        ));
    }

    public static function unknownRenderer(string $renderer): self
    {
        return new self(sprintf(
            'Unknown attachments.renderer [%s]. Supported values are: auto, pdftoppm, imagick.',
            $renderer,
        ));
    }

    public static function renderFailed(string $filename, string $renderer, string $reason): self
    {
        return new self(sprintf(
            'Rendering PDF [%s] with %s failed: %s',
            $filename,
            $renderer,
            $reason !== '' ? $reason : 'unknown renderer error',
        ));
    }

    public static function emptyDocument(string $filename): self
    {
        return new self(sprintf('Document [%s] is empty or could not be read.', $filename));
    }
}
