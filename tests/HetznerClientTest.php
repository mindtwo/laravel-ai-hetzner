<?php

use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Mindtwo\LaravelAiHetzner\Attachments\PdfMode;
use Mindtwo\LaravelAiHetzner\Enums\ApiMode;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;
use Mindtwo\LaravelAiHetzner\Enums\ReasoningEffort;
use Mindtwo\LaravelAiHetzner\Exceptions\HetznerApiException;
use Mindtwo\LaravelAiHetzner\Facades\Hetzner;
use Mindtwo\LaravelAiHetzner\HetznerOptions;

beforeEach(function () {
    Http::preventStrayRequests();

    config()->set('ai.providers.hetzner', [
        'driver' => 'hetzner',
        'key' => 'htz-secret-token',
        'url' => 'https://inference.hetzner.com/v1',
        'api' => 'chat',
        'models' => config('ai-hetzner.models'),
    ]);
});

function fakeHetznerCatalog(): array
{
    return [
        'object' => 'list',
        'data' => [
            ['id' => 'Aleph-Alpha/Kolibri-1', 'object' => 'model', 'owned_by' => 'hetzner', 'max_model_len' => 262144],
            ['id' => 'BAAI/bge-m3', 'object' => 'model', 'owned_by' => 'hetzner', 'max_model_len' => 8192],
            ['id' => 'baai/bge-m3', 'object' => 'model', 'owned_by' => 'hetzner', 'max_model_len' => 8192],
            ['id' => 'z-ai/glm-5.3', 'object' => 'model', 'owned_by' => 'hetzner', 'max_model_len' => 1048576],
            ['id' => 'z-ai/glm-5.3-flash', 'object' => 'model', 'owned_by' => 'hetzner', 'max_model_len' => 1048576],
            ['id' => 'zai-org/GLM-5.3', 'object' => 'model', 'owned_by' => 'hetzner', 'max_model_len' => 1048576],
            ['id' => 'zai-org/GLM-5.3-Flash', 'object' => 'model', 'owned_by' => 'hetzner', 'max_model_len' => 1048576],
        ],
    ];
}

it('builds fluent hetzner options cleanly', function () {
    $options = HetznerOptions::make()
        ->usingChatCompletions()
        ->reasoningEffort(ReasoningEffort::Medium)
        ->seed(123)
        ->stop(['END'])
        ->topP(0.9)
        ->logprobs(topLogprobs: 3)
        ->jsonObject()
        ->pdfMode(PdfMode::Images, maxPages: 15, dpi: 150, renderer: 'pdftoppm')
        ->inlineRemoteImages(false)
        ->with('n', 1)
        ->toArray();

    expect($options)->toMatchArray([
        'api' => 'chat',
        'reasoning_effort' => 'medium',
        'seed' => 123,
        'stop' => ['END'],
        'top_p' => 0.9,
        'logprobs' => true,
        'top_logprobs' => 3,
        'response_format' => ['type' => 'json_object'],
        'attachments' => [
            'pdf' => 'images',
            'max_pages' => 15,
            'dpi' => 150,
            'renderer' => 'pdftoppm',
            'inline_remote_images' => false,
        ],
        'n' => 1,
    ])
        ->and(ApiMode::parse('anthropic'))->toBe(ApiMode::Messages)
        ->and(ApiMode::parse('openai_responses'))->toBe(ApiMode::Responses);
});

it('discovers models and matches primary huggingface ids against hetzner secondary ids', function () {
    Http::fake([
        'inference.hetzner.com/v1/models' => Http::response(fakeHetznerCatalog()),
    ]);

    expect(Hetzner::health())->toBeTrue();

    $models = Hetzner::models();
    $unique = Hetzner::uniqueModels();

    expect($models)->toHaveCount(7)
        ->and($unique)->toHaveCount(4)
        ->and($models[4]->id)->toBe('z-ai/glm-5.3-flash')
        ->and($models[4]->canonicalId)->toBe(HetznerModel::Glm53Flash->value)
        ->and($models[4]->supportsVision)->toBeTrue()
        ->and($models[4]->contextWindow)->toBe(1_048_576)
        ->and(Hetzner::hasModel(HetznerModel::Glm53Flash))->toBeTrue()
        ->and(Hetzner::hasModel('zai-org/GLM-5.3'))->toBeTrue()
        ->and(Hetzner::hasModel('BAAI/bge-m3'))->toBeTrue()
        ->and(Hetzner::hasModel('nonexistent/model'))->toBeFalse()
        ->and(Hetzner::contextWindow('kolibri'))->toBe(262_144);
});

it('counts tokens server-side via post /v1/messages/count_tokens and checks context window fit', function () {
    Http::fake([
        'inference.hetzner.com/v1/messages/count_tokens' => Http::response(['input_tokens' => 1_200]),
    ]);

    $count = Hetzner::countTokens(
        input: 'Summarize our GDPR policy.',
        instructions: 'Answer in German.',
        model: 'kolibri',
    );

    expect($count->inputTokens)->toBe(1_200)
        ->and($count->contextWindow)->toBe(262_144)
        ->and($count->remaining())->toBe(260_944)
        ->and($count->fits(reserve: 4_000))->toBeTrue()
        ->and(Hetzner::fits('Summarize our GDPR policy.', reserve: 262_000, model: 'kolibri'))->toBeFalse();

    Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://inference.hetzner.com/v1/messages/count_tokens'
        && $request->header('Authorization') === ['Bearer htz-secret-token']
        && $request->header('anthropic-version') === ['2023-06-01']
        && ($request['model'] ?? null) === HetznerModel::Kolibri1->value
        && ($request['system'] ?? null) === 'Answer in German.'
        && ($request['messages'] ?? null) === [['role' => 'user', 'content' => 'Summarize our GDPR policy.']]);
});

it('validates non-hetzner connections and runs the hetzner:status artisan command', function () {
    config()->set('ai.providers.openai', ['driver' => 'openai']);

    expect(static fn () => Hetzner::connection('openai'))
        ->toThrow(HetznerApiException::class, 'is not configured with the "hetzner" driver');

    Http::fake([
        'inference.hetzner.com/v1/models' => Http::response(fakeHetznerCatalog()),
    ]);

    $this->artisan('hetzner:status')
        ->expectsOutputToContain('zai-org/GLM-5.3-Flash (1,048,576 tokens)')
        ->expectsOutputToContain('Aleph-Alpha/Kolibri-1 (262,144 tokens)')
        ->assertSuccessful();
});

it('fails hetzner:status when the configured default model is not served', function () {
    config()->set('ai.providers.hetzner.models.text.default', 'unknown/model-x');
    Hetzner::purge();

    Http::fake([
        'inference.hetzner.com/v1/models' => Http::response(fakeHetznerCatalog()),
    ]);

    $this->artisan('hetzner:status')->assertFailed();
});

it('honors dotted context window overrides without fetching models', function () {
    config()->set('ai.providers.hetzner.models.context_windows', ['zai-org/GLM-5.3' => 999, 'custom/model.v2' => 555]);
    expect(Hetzner::contextWindow('glm'))->toBe(999)
        ->and(Hetzner::contextWindow('custom/model.v2'))->toBe(555);
    Http::assertNothingSent();
});

it('discovers custom model context windows for token checks and distinguishes unknown windows', function () {
    Http::fake([
        'inference.hetzner.com/v1/models' => Http::response(['data' => [
            ['id' => 'custom/model.v2', 'max_model_len' => 2048], ['id' => 'custom/unknown'],
        ]]),
        'inference.hetzner.com/v1/messages/count_tokens' => Http::response(['input_tokens' => 50]),
    ]);
    expect(Hetzner::countTokens('Hello', model: 'custom/model.v2')->contextWindow)->toBe(2048);
    expect(fn () => Hetzner::contextWindow('custom/unknown'))->toThrow(HetznerApiException::class, 'is served');
    expect(fn () => Hetzner::contextWindow('custom/missing'))->toThrow(HetznerApiException::class, 'does not currently serve');
});

it('uses the same base url for prompts, embeddings and client tools', function (string $base, string $normalized) {
    config()->set('ai.providers.hetzner.url', $base);
    Http::fake([
        $normalized.'/models' => Http::response(['data' => []]),
        $normalized.'/embeddings' => Http::response(['data' => [['index' => 0, 'embedding' => array_fill(0, 1024, 0.1)]], 'usage' => ['total_tokens' => 1]]),
        $normalized.'/chat/completions' => Http::response([
            'id' => 'chat-1', 'model' => 'test', 'choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        ]),
    ]);
    Hetzner::models();
    expect(\Laravel\Ai\agent()->prompt('Hi', provider: 'hetzner')->text)->toBe('ok');
    Http::assertSentCount(2);
})->with([
    ['https://inference.hetzner.com', 'https://inference.hetzner.com/v1'],
    ['https://proxy.test/custom/api/', 'https://proxy.test/custom/api'],
]);

it('reports status with one catalog request and handles invalid connections cleanly', function () {
    Http::fake(['inference.hetzner.com/v1/models' => Http::response(['data' => [['id' => 'zai-org/GLM-5.3-Flash']]])]);
    $this->artisan('hetzner:status')->expectsOutputToContain('BAAI/bge-m3 not served')->assertSuccessful();
    Http::assertSentCount(1);
    $this->artisan('hetzner:status nonexistent')->expectsOutputToContain('nonexistent')->assertFailed();
});

it('wraps client HTTP failures with status and cause', function (int $status) {
    Http::fake(['inference.hetzner.com/v1/models' => Http::response(['error' => ['message' => 'bad request']], $status)]);
    try {
        Hetzner::models();
        test()->fail('Expected an API exception.');
    } catch (HetznerApiException $e) {
        expect($e->getPrevious())->toBeInstanceOf(RequestException::class)
            ->and($e->getMessage())->toContain((string) $status);
    }
})->with([401, 413, 429, 504]);
