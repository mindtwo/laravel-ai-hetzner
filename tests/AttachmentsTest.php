<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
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
