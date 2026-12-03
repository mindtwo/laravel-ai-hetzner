<?php

namespace Mindtwo\LaravelAiHetzner\Attachments\Renderers;

interface PdfRenderer
{
    public function name(): string;

    public function isAvailable(): bool;

    /**
     * Render a PDF document into raw JPEG page blobs.
     *
     * @return list<string>
     */
    public function render(string $pdf, string $filename, int $maxPages, int $dpi): array;
}
