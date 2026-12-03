# Attachments and Vision

The Hetzner Inference API enforces three platform rules for media and document inputs:

1. **No external image URL fetching**: Vision endpoints reject remote `https://...` URLs in `image_url` blocks; images must be transmitted inline as base64 data URLs (`data:image/png;base64,...`).
2. **No server-side file storage**: Consistent with zero data retention, Hetzner exposes no `/v1/files` endpoint and accepts no `file` content blocks.
3. **32 MiB request ceiling**: Requests larger than 32 MiB are rejected with `413 Content Too Large`.

`mindtwo/laravel-ai-hetzner` handles all three constraints on your application server before the inference request leaves. Remote sources may be fetched first.

## Vision and automatic remote image inlining

`zai-org/GLM-5.3-Flash` (`HetznerModel::Glm53Flash`, configured as both the `default` and `vision` model) supports multimodal image inputs.

Local and base64 images (`Image::fromPath()`, `Image::fromStorage()`, `Image::fromBase64()`) are encoded directly. When `attachments.inline_remote_images` is `true` (the default), `Image::fromUrl()` attachments are downloaded by your Laravel app, inspected for their MIME type, and converted into inline base64 data URLs automatically:

```php
use Laravel\Ai\Files\Image;

use function Laravel\Ai\agent;

$response = agent(instructions: 'Describe the architecture diagram.')
    ->prompt(
        'List every service and arrow in this diagram.',
        [Image::fromUrl('https://internal.example.org/diagrams/checkout-flow.png')],
        provider: 'hetzner',
        model: 'glm-flash',
    );
```

If outbound image fetching from your app server is undesired (for example, to prevent SSRF on untrusted user URLs), set `HETZNER_AI_INLINE_REMOTE_IMAGES=false` or `HetznerOptions::make()->inlineRemoteImages(false)`. Passing External HTTP(S) `Image::fromUrl()` links will then throw `UnsupportedAttachmentException` pre-flight before any network call occurs.

## Document attachment matrix

| Attachment type | Driver behavior |
|:----------------|:----------------|
| `text/*`, Markdown, JSON, `+json`, XML, `+xml`, YAML, CSV, SQL | Converted to UTF-8 (BOM stripped) and inlined as `<document name="...">...</document>` |
| `application/pdf` | Converted according to the active `PdfMode` (`text`, `images`, or `both`) |
| Binary office files (`DOCX`, `XLSX`, `PPTX`, archives) | Throws `UnsupportedAttachmentException` pre-flight; convert to Markdown or text first |
| Provider file IDs (`Document::fromId()`, `Image::fromId()`) | Throws `UnsupportedAttachmentException` pre-flight (Hetzner has no file storage) |
| Local / storage / uploaded images | Sent inline as base64 (part order is preserved in `chat` mode) |

Multiple images, text documents, and PDFs can be combined in a single prompt. In `chat` mode, `MessageMap` preserves the exact interleaved sequence of parts so each `[filename.pdf, page 2 of 5]` label immediately precedes its rendered page JPEG. `responses` and `messages` use Prism's grouped text/image mapping, so page labels precede the image group rather than each individual image.

## PDF modes

| Mode (`PdfMode`) | Sent to Hetzner | Required packages / binaries | Recommended use case |
|:-----------------|:----------------|:-----------------------------|:---------------------|
| `text` (default) | Extracted text layer wrapped in `<document>` | `smalot/pdfparser` (`^2.12`) | Digital contracts, invoices, reports with selectable text; lowest token usage |
| `images` | One JPEG per page with `[name, page X of Y]` labels | `pdftoppm` (`poppler`) or `ext-imagick` + Ghostscript; vision model (`GLM-5.3-Flash`) | Scanned PDFs, forms, charts, visual layouts |
| `both` | Extracted text layer followed by labelled page JPEGs | Both `smalot/pdfparser` and a PDF renderer; vision model (`GLM-5.3-Flash`) | Exact text quoting combined with charts, tables, and visual context |

Install optional PDF dependencies on macOS or Debian/Ubuntu:

```bash
composer require smalot/pdfparser

# macOS (Homebrew):
brew install poppler

# Debian / Ubuntu:
apt-get install -y poppler-utils
```

Override PDF settings per agent without affecting other agents:

```php
use Mindtwo\LaravelAiHetzner\Attachments\PdfMode;
use Mindtwo\LaravelAiHetzner\HetznerOptions;

HetznerOptions::make()
    ->pdfMode(PdfMode::Images, maxPages: 30, dpi: 150, renderer: 'pdftoppm')
    ->toArray();
```

## Privacy-safe pre-flight failures

Every attachment error—missing parser/renderer, scanned PDF without a text layer in `text` mode, password-protected or corrupted PDF, page count exceeding `max_pages`, or estimated payload exceeding `max_request_bytes` (32 MiB)—throws `Mindtwo\LaravelAiHetzner\Exceptions\UnsupportedAttachmentException` **before** any inference request is transmitted. Remote attachments still require a download from their source URL; HTTP failures and empty downloads are rejected before inference:

```php
use Laravel\Ai\Files\Document;
use Mindtwo\LaravelAiHetzner\Exceptions\UnsupportedAttachmentException;

try {
    $summary = $agent->prompt(
        'Summarize the quarterly report.',
        [Document::fromStorage('reports/q4-scan.pdf')],
    );
} catch (UnsupportedAttachmentException $e) {
    report($e); // The inference request was not sent; remote source downloads may already have occurred
}
```

`UnsupportedAttachmentException` extends `Laravel\Ai\Exceptions\AiException` directly and does **not** implement `FailoverableException`. Configuring `provider: ['hetzner', 'openai']` will never silently forward a confidential European document to a non-EU provider when an attachment check fails.

## Processing very large or complex documents

For 100+ page documents or dense financial table extraction where sending dozens of high-DPI page images is impractical, pre-convert documents to structured Markdown using self-hosted [Docling](https://github.com/docling-project/docling) (`docling-serve`) or add an OCR text layer with [OCRmyPDF](https://github.com/ocrmypdf/OCRmyPDF), then attach the Markdown via `Document::fromString($markdown, 'text/markdown')`.
