<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Embeddings;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;

beforeEach(function () {
    Http::preventStrayRequests();

    config()->set('ai.providers.hetzner', [
        'driver' => 'hetzner',
        'key' => 'htz-secret-token',
        'url' => 'https://inference.hetzner.com/v1',
        'models' => config('ai-hetzner.models'),
    ]);
});

it('generates bge-m3 embeddings without sending the unsupported dimensions parameter', function () {
    $vector = array_fill(0, 1024, 0.0125);

    Http::fake([
        'inference.hetzner.com/v1/embeddings' => Http::response([
            'object' => 'list',
            'model' => HetznerModel::BgeM3->value,
            'data' => [
                ['object' => 'embedding', 'index' => 0, 'embedding' => $vector],
            ],
            'usage' => ['prompt_tokens' => 6, 'total_tokens' => 6],
        ]),
    ]);

    $response = Embeddings::for(['Datenschutz in Europa'])->generate(provider: 'hetzner');

    expect($response->embeddings)->toHaveCount(1)
        ->and($response->embeddings[0])->toHaveCount(1024)
        ->and($response->usage->inputTokens)->toBe(6);

    Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://inference.hetzner.com/v1/embeddings'
        && $request->header('Authorization') === ['Bearer htz-secret-token']
        && $request['model'] === HetznerModel::BgeM3->value
        && $request['input'] === ['Datenschutz in Europa']
        && ! array_key_exists('dimensions', $request->data()));
});

it('rejects custom dimensions pre-flight for fixed-dimension bge-m3', function () {
    try {
        Embeddings::for(['Hello'])->dimensions(512)->generate(provider: 'hetzner', model: 'bge-m3');
    } finally {
        Http::assertNothingSent();
    }
})->throws(InvalidArgumentException::class, 'outputs fixed 1024-dimensional vectors and does not support custom dimensions');

it('forwards dimensions and encoding_format for custom matryoshka embedding models', function () {
    config()->set('ai.providers.hetzner.models.embeddings.encoding_format', 'float');

    Http::fake([
        'inference.hetzner.com/v1/embeddings' => Http::response([
            'object' => 'list',
            'model' => 'Qwen/Qwen3-Embedding-8B',
            'data' => [
                ['object' => 'embedding', 'index' => 0, 'embedding' => array_fill(0, 512, 0.1)],
            ],
            'usage' => ['total_tokens' => 4],
        ]),
    ]);

    $response = Embeddings::for(['Matryoshka test'])
        ->dimensions(512)
        ->generate(provider: 'hetzner', model: 'Qwen/Qwen3-Embedding-8B');

    expect($response->embeddings[0])->toHaveCount(512);

    Http::assertSent(static fn (Request $request): bool => $request['model'] === 'Qwen/Qwen3-Embedding-8B'
        && $request['dimensions'] === 512
        && $request['encoding_format'] === 'float');
});

it('decodes base64 little-endian float32 embedding payloads when encoding_format is base64', function () {
    config()->set('ai.providers.hetzner.models.embeddings.encoding_format', 'base64');

    $expected = array_map(static fn (int $i): float => round(($i + 1) / 1024, 5), range(0, 1023));
    $base64 = base64_encode(pack('g*', ...$expected));

    Http::fake([
        'inference.hetzner.com/v1/embeddings' => Http::response([
            'object' => 'list',
            'model' => HetznerModel::BgeM3->value,
            'data' => [
                ['object' => 'embedding', 'index' => 0, 'embedding' => $base64],
            ],
            'usage' => ['total_tokens' => 5],
        ]),
    ]);

    $response = Embeddings::for(['Base64 test'])->generate(provider: 'hetzner');

    expect($response->embeddings[0])->toHaveCount(1024)
        ->and(abs($response->embeddings[0][0] - $expected[0]))->toBeLessThan(1e-5)
        ->and(abs($response->embeddings[0][1023] - $expected[1023]))->toBeLessThan(1e-5);
});
