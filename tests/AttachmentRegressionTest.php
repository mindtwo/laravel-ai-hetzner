<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\Image;
use Mindtwo\LaravelAiHetzner\Attachments\Renderers\PdftoppmRenderer;
use Mindtwo\LaravelAiHetzner\Exceptions\HetznerApiException;
use Mindtwo\LaravelAiHetzner\Exceptions\UnsupportedAttachmentException;
use Mindtwo\LaravelAiHetzner\Facades\Hetzner;

use function Laravel\Ai\agent;

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ai.providers.hetzner.key', 'test-token');
});

it('wraps unreachable attachment sources and client endpoints', function () {
    Http::fake(fn () => throw new ConnectionException('offline'));
    expect(fn () => agent()->prompt('Hi', [Image::fromUrl('https://cdn.test/image.png')], provider: 'hetzner'))
        ->toThrow(UnsupportedAttachmentException::class, 'Failed to download remote image');
    expect(fn () => agent()->prompt('Hi', [Document::fromUrl('https://cdn.test/report.pdf')], provider: 'hetzner'))
        ->toThrow(UnsupportedAttachmentException::class, 'Failed to download remote document');
    expect(fn () => Hetzner::models())->toThrow(HetznerApiException::class, 'could not reach');
});

it('rejects empty renderer output even when the renderer process succeeds', function () {
    Process::fake(['*' => Process::result(exitCode: 0)]);
    expect(fn () => (new PdftoppmRenderer)->render(makePdf('Hello'), 'report.pdf', 5, 72))
        ->toThrow(UnsupportedAttachmentException::class, 'No page images');
});
