<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Http;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;
use Mindtwo\LaravelAiHetzner\Exceptions\HetznerApiException;
use Mindtwo\LaravelAiHetzner\Facades\Hetzner;
use Prism\Prism\Facades\Prism;

use function Laravel\Ai\agent;

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ai.providers.hetzner.key', 'test-token');
});

it('keeps explicit SDK timeouts and applies configured timeouts to utilities and standalone Prism', function () {
    config()->set('ai.providers.hetzner.timeout', 190);
    $timeouts = [];
    Http::fake(function (Request $request, array $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'];

        return Http::response(str_ends_with($request->url(), '/models') ? ['data' => []] : compatibilityResponse('chat', false, false));
    });
    agent()->prompt('Hi', provider: 'hetzner', timeout: 60);
    agent()->prompt('Hi', provider: 'hetzner', timeout: 90);
    agent()->prompt('Hi', provider: 'hetzner');
    Hetzner::models();
    Prism::text()->using('hetzner', HetznerModel::Glm53Flash->value)->withPrompt('Hi')->asText();
    expect($timeouts)->toBe([60, 90, 60, 190, 190]);
});

it('uses defaults for blank environment values while preserving false and zero', function () {
    $repository = Env::getRepository();
    $values = [
        'HETZNER_AI_API_KEY' => '', 'HETZNER_INFERENCE_TOKEN' => 'fallback-test', 'HETZNER_AI_SEED' => '',
        'HETZNER_AI_TIMEOUT' => '', 'HETZNER_AI_INLINE_REMOTE_IMAGES' => '', 'HETZNER_AI_PDF_MAX_PAGES' => '',
        'HETZNER_AI_PDF_DPI' => '', 'HETZNER_AI_MAX_REQUEST_BYTES' => '',
    ];
    $original = [];
    try {
        foreach ($values as $key => $value) {
            $original[$key] = $repository->get($key);
            $repository->set($key, $value);
        }
        $config = require __DIR__.'/../config/ai-hetzner.php';
        expect($config['key'])->toBe('fallback-test')->and($config['options'])->not->toHaveKey('seed')
            ->and($config['timeout'])->toBe(120)->and($config['attachments']['inline_remote_images'])->toBeTrue()
            ->and($config['attachments']['max_pages'])->toBe(20)->and($config['attachments']['dpi'])->toBe(144)
            ->and($config['attachments']['max_request_bytes'])->toBe(33554432);
        $repository->set('HETZNER_AI_SEED', '0');
        $repository->set('HETZNER_AI_INLINE_REMOTE_IMAGES', 'false');
        $config = require __DIR__.'/../config/ai-hetzner.php';
        expect($config['options']['seed'])->toBe(0)->and($config['attachments']['inline_remote_images'])->toBeFalse();
    } finally {
        foreach ($original as $key => $value) {
            $value === null ? $repository->clear($key) : $repository->set($key, $value);
        }
    }
});

it('keeps secondary connections independent from the primary connection options', function () {
    config()->set('ai.providers.hetzner.options', ['seed' => 123]);
    config()->set('ai.providers.secondary', ['driver' => 'hetzner', 'key' => 'secondary-token']);
    Http::fake(['inference.hetzner.com/v1/chat/completions' => Http::response(compatibilityResponse('chat', false, false))]);
    agent()->prompt('Hi', provider: 'secondary');
    Http::assertSent(static fn (Request $r): bool => ! isset($r['seed']) && $r->hasHeader('Authorization', 'Bearer secondary-token'));
});

it('rejects missing client credentials and reports invalid status configuration without sending requests', function () {
    config()->set('ai.providers.hetzner.key', '');
    expect(fn () => Hetzner::models())->toThrow(HetznerApiException::class, 'No Hetzner Inference Token');
    config()->set('ai.providers.hetzner.attachments.pdf', 'invalid');
    $this->artisan('hetzner:status')->expectsOutputToContain('Invalid Hetzner attachments.pdf mode')->assertFailed();
    Http::assertNothingSent();
});
