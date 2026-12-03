<?php

namespace Mindtwo\LaravelAiHetzner\Attachments;

use InvalidArgumentException;

final readonly class AttachmentOptions
{
    public function __construct(
        public PdfMode $pdf = PdfMode::Text,
        public string $renderer = 'auto',
        public string $pdftoppm = 'pdftoppm',
        public int $maxPages = 20,
        public int $dpi = 144,
        public bool $inlineRemoteImages = true,
        public int $maxRequestBytes = 33_554_432,
    ) {}

    /**
     * Build attachment options from a configuration array.
     *
     * @param  array<string, mixed>  $options
     */
    public static function fromArray(array $options): self
    {
        $pdf = $options['pdf'] ?? PdfMode::Text;

        if (! $pdf instanceof PdfMode) {
            $pdf = PdfMode::tryFrom((string) $pdf) ?? throw new InvalidArgumentException(sprintf(
                'Invalid Hetzner attachments.pdf mode [%s]. Supported values are: text, images, both.',
                $pdf,
            ));
        }

        return new self(
            pdf: $pdf,
            renderer: (string) ($options['renderer'] ?? 'auto'),
            pdftoppm: (string) ($options['pdftoppm'] ?? 'pdftoppm'),
            maxPages: max(1, (int) ($options['max_pages'] ?? 20)),
            dpi: max(36, (int) ($options['dpi'] ?? 144)),
            inlineRemoteImages: (bool) ($options['inline_remote_images'] ?? true),
            maxRequestBytes: max(1024, (int) ($options['max_request_bytes'] ?? 32 * 1024 * 1024)),
        );
    }

    /**
     * Return a new instance merged with per-agent overrides.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function merge(array $overrides): self
    {
        if ($overrides === []) {
            return $this;
        }

        return self::fromArray([
            'pdf' => $this->pdf,
            'renderer' => $this->renderer,
            'pdftoppm' => $this->pdftoppm,
            'max_pages' => $this->maxPages,
            'dpi' => $this->dpi,
            'inline_remote_images' => $this->inlineRemoteImages,
            'max_request_bytes' => $this->maxRequestBytes,
            ...$overrides,
        ]);
    }
}
