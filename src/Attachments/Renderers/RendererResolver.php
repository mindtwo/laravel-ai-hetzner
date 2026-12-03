<?php

namespace Mindtwo\LaravelAiHetzner\Attachments\Renderers;

use Mindtwo\LaravelAiHetzner\Attachments\AttachmentOptions;
use Mindtwo\LaravelAiHetzner\Exceptions\UnsupportedAttachmentException;

class RendererResolver
{
    /**
     * Cached availability checks keyed by renderer name and binary path.
     *
     * @var array<string, bool>
     */
    protected array $available = [];

    public function resolve(AttachmentOptions $options, string $filename): PdfRenderer
    {
        $candidates = match ($options->renderer) {
            'auto' => [new PdftoppmRenderer($options->pdftoppm), new ImagickRenderer],
            'pdftoppm' => [new PdftoppmRenderer($options->pdftoppm)],
            'imagick' => [new ImagickRenderer],
            default => throw UnsupportedAttachmentException::unknownRenderer($options->renderer),
        };

        foreach ($candidates as $renderer) {
            $key = $renderer->name().':'.$options->pdftoppm;

            if ($this->available[$key] ??= $renderer->isAvailable()) {
                return $renderer;
            }
        }

        throw UnsupportedAttachmentException::noRenderer($filename, $options->renderer);
    }
}
