<?php

namespace Mindtwo\LaravelAiHetzner\Attachments;

enum PdfMode: string
{
    /** Extract text layer only via smalot/pdfparser. */
    case Text = 'text';

    /** Render every PDF page to a JPEG image for vision-capable models. */
    case Images = 'images';

    /** Combine extracted text layer and rendered page images. */
    case Both = 'both';

    public function needsText(): bool
    {
        return $this !== self::Images;
    }

    public function needsImages(): bool
    {
        return $this !== self::Text;
    }
}
