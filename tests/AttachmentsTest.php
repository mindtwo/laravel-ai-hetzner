<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Ai;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Promptable;
use Mindtwo\LaravelAiHetzner\Attachments\AttachmentOptions;
use Mindtwo\LaravelAiHetzner\Attachments\DocumentConverter;
use Mindtwo\LaravelAiHetzner\Attachments\PdfMode;
use Mindtwo\LaravelAiHetzner\Attachments\Renderers\PdftoppmRenderer;
use Mindtwo\LaravelAiHetzner\Attachments\Renderers\RendererResolver;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;
use Mindtwo\LaravelAiHetzner\Exceptions\UnsupportedAttachmentException;
use Mindtwo\LaravelAiHetzner\HetznerOptions;
use Prism\Prism\ValueObjects\Media\Document as PrismDocument;

use function Laravel\Ai\agent;

beforeEach(function () {
    Http::preventStrayRequests();

    config()->set('ai.providers.hetzner', [
        'driver' => 'hetzner',
        'key' => 'htz-secret-token',
        'url' => 'https://inference.hetzner.com/v1',
        'models' => config('ai-hetzner.models'),
        'attachments' => config('ai-hetzner.attachments'),
    ]);
});

function fakeChatEndpoint(): void
{
    Http::fake([
        'inference.hetzner.com/v1/chat/completions' => Http::response([
            'id' => 'chatcmpl-att-1',
            'model' => HetznerModel::Glm53Flash->value,
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Processed'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 15, 'completion_tokens' => 2],
        ]),
    ]);
}

function capturedUserParts(): array
{
    $parts = [];

    Http::assertSent(static function (Request $request) use (&$parts): bool {
        if (! str_ends_with($request->url(), '/chat/completions')) {
            return false;
        }

        $parts = collect($request['messages'])->firstWhere('role', 'user')['content'];

        return true;
    });

    return $parts;
}

it('downloads and inlines remote image urls as base64 data urls for hetzner vision compatibility', function () {
    Http::fake([
        'cdn.example.org/diagram.png' => Http::response('raw-png-bytes', 200, ['Content-Type' => 'image/png']),
        'inference.hetzner.com/v1/chat/completions' => Http::response([
            'id' => 'chatcmpl-img-1',
            'model' => HetznerModel::Glm53Flash->value,
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Architecture diagram'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 3],
        ]),
    ]);

    $response = agent(instructions: 'Describe the image.')->prompt(
        'What is shown here?',
        [Image::fromUrl('https://cdn.example.org/diagram.png')],
        provider: 'hetzner',
    );

    expect($response->text)->toBe('Architecture diagram');

    $parts = capturedUserParts();
    expect($parts[0]['type'])->toBe('image_url')
        ->and($parts[0]['image_url']['url'])->toBe('data:image/png;base64,'.base64_encode('raw-png-bytes'));
});

it('fails pre-flight with a clear explanation when remote image url inlining is disabled', function () {
    config()->set('ai.providers.hetzner.attachments.inline_remote_images', false);

    try {
        agent(instructions: 'Describe.')->prompt(
            'Check image.',
            [Image::fromUrl('https://cdn.example.org/diagram.png')],
            provider: 'hetzner',
        );
    } finally {
        Http::assertNothingSent();
    }
})->throws(UnsupportedAttachmentException::class, 'does not fetch external image URLs');

it('enforces hetzners 32 mib request payload limit pre-flight', function () {
    config()->set('ai.providers.hetzner.attachments.max_request_bytes', 2048);

    try {
        agent(instructions: 'Summarise.')->prompt(
            'Read this.',
            [Document::fromString(str_repeat('A', 4096), 'text/plain')->as('huge.txt')],
            provider: 'hetzner',
        );
    } finally {
        Http::assertNothingSent();
    }
})->throws(UnsupportedAttachmentException::class, 'request limit (HTTP 413)');

it('inlines text documents and extracts pdf text and page images in order', function () {
    fakeChatEndpoint();
    useFakeRenderer(pages: 2);

    $agent = new class implements Agent, HasProviderOptions
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Compare.';
        }

        public function providerOptions(Lab|string $provider): array
        {
            return HetznerOptions::make()
                ->pdfMode(PdfMode::Both, maxPages: 10)
                ->seed(99)
                ->toArray();
        }
    };

    $agent->prompt('Compare notes and report.', [
        Document::fromString('Call notes', 'text/plain')->as('notes.txt'),
        Document::fromString(makePdf('Q4 Revenue'), 'application/pdf')->as('q4.pdf'),
    ], provider: 'hetzner');

    $parts = capturedUserParts();

    expect($parts)->toHaveCount(5)
        ->and($parts[0]['text'])->toContain('<document name="notes.txt">', 'Call notes', 'Q4 Revenue', '[q4.pdf, page 1 of 2]')
        ->and($parts[1]['image_url']['url'])->toBe('data:image/jpeg;base64,'.base64_encode('jpeg-page-1'))
        ->and($parts[2]['text'])->toBe("[q4.pdf, page 2 of 2]\n")
        ->and($parts[3]['image_url']['url'])->toBe('data:image/jpeg;base64,'.base64_encode('jpeg-page-2'))
        ->and($parts[4]['text'])->toContain('Compare notes and report.');

    Http::assertSent(static fn (Request $r): bool => ! array_key_exists('attachments', $r->data()) && $r['seed'] === 99);
});

it('validates unsupported documents, damaged pdfs, missing renderers, and real pdftoppm rendering', function () {
    expect(static fn () => (new DocumentConverter)->toText(PrismDocument::fromFileId('file-abc')))
        ->toThrow(UnsupportedAttachmentException::class, 'zero data retention and no file storage');

    expect(static fn () => (new DocumentConverter)->toText(PrismDocument::fromRawContent('%PDF-1.4 bad', 'application/pdf', 'bad.pdf')))
        ->toThrow(UnsupportedAttachmentException::class, 'could not be parsed');

    expect(static fn () => (new RendererResolver)->resolve(new AttachmentOptions(renderer: 'pdftoppm', pdftoppm: '/missing/pdftoppm'), 'doc.pdf'))
        ->toThrow(UnsupportedAttachmentException::class, 'Install poppler');

    $pdftoppm = new PdftoppmRenderer;
    if ($pdftoppm->isAvailable()) {
        $pages = $pdftoppm->render(makePdf('Hello Hetzner', pages: 2), 'report.pdf', maxPages: 5, dpi: 72);
        expect($pages)->toHaveCount(2)
            ->and(substr($pages[0], 0, 3))->toBe("\xFF\xD8\xFF");
    }
});

it('fetches a remote image once and sniffs its bytes for extensionless downloads', function () {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aL1cAAAAASUVORK5CYII=');
    Http::fake(['cdn.example.org/download' => Http::response($png, 200, ['Content-Type' => 'application/octet-stream'])]);
    fakeChatEndpoint();

    agent()->prompt('Describe.', [Image::fromUrl('https://cdn.example.org/download')], provider: 'hetzner');

    expect(capturedUserParts()[0]['image_url']['url'])->toStartWith('data:image/png;base64,');
    Http::assertSentCount(2);
});

it('normalizes image data urls into base64 blocks for messages without downloading them', function () {
    config()->set('ai.providers.hetzner.api', 'messages');
    Http::fake(['inference.hetzner.com/v1/messages' => Http::response([
        'id' => 'msg-1', 'type' => 'message', 'role' => 'assistant', 'model' => HetznerModel::Glm53Flash->value,
        'content' => [['type' => 'text', 'text' => 'Processed']], 'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ])]);

    agent()->prompt('Describe.', [Image::fromUrl('data:image/png;base64,'.base64_encode('png-bytes'))], provider: 'hetzner');

    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => data_get($request->data(), 'messages.0.content.1.source.type') === 'base64'
        && data_get($request->data(), 'messages.0.content.1.source.data') === base64_encode('png-bytes'));
});

it('rejects invalid data urls and provider image ids before network traffic', function (string $input) {
    try {
        $image = $input === 'file-id' ? Image::fromId('file-abc') : Image::fromUrl($input);
        agent()->prompt('Describe.', [$image], provider: 'hetzner');
    } finally {
        Http::assertNothingSent();
    }
})->with(['file-id', 'data:image/png;base64,%%%bad', 'data:image/png;base64,', 'data:text/plain;base64,YQ=='])
    ->throws(UnsupportedAttachmentException::class);

it('wraps remote image failures and rejects empty downloads', function (int $status) {
    Http::fake(['cdn.example.org/bad.png' => Http::response('', $status)]);

    expect(fn () => agent()->prompt('Describe.', [Image::fromUrl('https://cdn.example.org/bad.png')], provider: 'hetzner'))
        ->toThrow(UnsupportedAttachmentException::class, 'Failed to download remote image');
    Http::assertSentCount(1);
})->with([200, 403, 500]);

it('rejects failed remote document downloads instead of sending error pages to the model', function (int $status) {
    Http::fake(['cdn.example.org/report.pdf' => Http::response('<html>Error</html>', $status, ['Content-Type' => 'text/html'])]);

    expect(fn () => agent()->prompt('Read.', [Document::fromUrl('https://cdn.example.org/report.pdf')], provider: 'hetzner'))
        ->toThrow(UnsupportedAttachmentException::class, 'Failed to download remote document');
    Http::assertSentCount(1);
})->with([403, 404, 500]);

it('accepts remote text documents with parameterized mime types using one download', function () {
    Http::fake(['cdn.example.org/report.json' => Http::response('{"value":0}', 200, ['Content-Type' => 'application/json; charset=utf-8'])]);
    fakeChatEndpoint();

    agent()->prompt('Read.', [Document::fromUrl('https://cdn.example.org/report.json')], provider: 'hetzner');

    expect(capturedUserParts()[0]['text'])->toContain('report.json', '{"value":0}');
    Http::assertSentCount(2);
});

it('accepts sql mime types and reports no text, too many pages, and unsupported binary documents', function () {
    $converter = new DocumentConverter;
    expect($converter->toText(PrismDocument::fromRawContent('select 1;', 'application/x-sql; charset=utf-8'))->text)->toContain('select 1;');
    expect(fn () => $converter->toText(PrismDocument::fromRawContent(makePdf(), 'application/pdf')))
        ->toThrow(UnsupportedAttachmentException::class, 'no extractable text layer');
    expect(fn () => $converter->toText(PrismDocument::fromRawContent('binary', 'application/zip')))
        ->toThrow(UnsupportedAttachmentException::class, 'cannot be sent directly');

    useFakeRenderer(pages: 2);
    config()->set('ai.providers.hetzner.attachments.pdf', 'images');
    config()->set('ai.providers.hetzner.attachments.max_pages', 1);
    expect(fn () => agent()->prompt('Read.', [Document::fromString(makePdf(), 'application/pdf')], provider: 'hetzner'))
        ->toThrow(UnsupportedAttachmentException::class, '1-page limit');
    Http::assertNothingSent();
});

it('rejects empty renders and large base64 images before inference', function () {
    useFakeRenderer(pages: 0);
    config()->set('ai.providers.hetzner.attachments.pdf', 'images');
    expect(fn () => agent()->prompt('Read.', [Document::fromString(makePdf(), 'application/pdf')], provider: 'hetzner'))
        ->toThrow(UnsupportedAttachmentException::class, 'No page images');

    config()->set('ai.providers.hetzner.attachments.max_request_bytes', 1024);
    Ai::forgetInstance('hetzner');
    expect(fn () => agent()->prompt('Describe.', [Image::fromBase64(base64_encode(str_repeat('x', 2048)), 'image/png')], provider: 'hetzner'))
        ->toThrow(UnsupportedAttachmentException::class, 'request limit (HTTP 413)');
    Http::assertNothingSent();
});
