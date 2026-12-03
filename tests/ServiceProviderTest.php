<?php

use Illuminate\Support\Facades\Http;
use Laravel\Ai\Ai;
use Laravel\Ai\Exceptions\AiException;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;
use Mindtwo\LaravelAiHetzner\HetznerProvider;
use Mindtwo\LaravelAiHetzner\HetznerServiceProvider;

use function Laravel\Ai\agent;

it('registers the package config as the default hetzner connection with sensible eu model defaults', function () {
    $provider = Ai::textProvider('hetzner');

    expect(config('ai.providers.hetzner'))
        ->driver->toBe('hetzner')
        ->url->toBe('https://inference.hetzner.com/v1')
        ->api->toBe('chat')
        ->and($provider)->toBeInstanceOf(HetznerProvider::class)
        ->and($provider->defaultTextModel())->toBe(HetznerModel::Glm53Flash->value)
        ->and($provider->cheapestTextModel())->toBe(HetznerModel::Kolibri1->value)
        ->and($provider->smartestTextModel())->toBe(HetznerModel::Glm53->value)
        ->and($provider->visionTextModel())->toBe(HetznerModel::Glm53Flash->value)
        ->and($provider->defaultEmbeddingsModel())->toBe(HetznerModel::BgeM3->value)
        ->and($provider->defaultEmbeddingsDimensions())->toBe(1024);
});

it('preserves a hetzner connection already defined by the host application', function () {
    config()->set('ai.providers.hetzner', [
        'driver' => 'hetzner',
        'url' => 'https://custom-proxy.hetzner.internal/v1',
        'key' => 'custom-token',
    ]);

    (new HetznerServiceProvider(app()))->register();

    expect(config('ai.providers.hetzner.url'))->toBe('https://custom-proxy.hetzner.internal/v1');
});

it('resolves built-in aliases, custom config aliases, and arbitrary future model ids', function () {
    config()->set('ai.providers.hetzner.models.aliases.german-fast', 'Aleph-Alpha/Kolibri-1');

    /** @var HetznerProvider $provider */
    $provider = Ai::textProvider('hetzner');

    expect($provider->resolveModel('glm'))->toBe('zai-org/GLM-5.3')
        ->and($provider->resolveModel('glm-flash'))->toBe('zai-org/GLM-5.3-Flash')
        ->and($provider->resolveModel('z-ai/glm-5.3-flash'))->toBe('zai-org/GLM-5.3-Flash')
        ->and($provider->resolveModel('kolibri'))->toBe('Aleph-Alpha/Kolibri-1')
        ->and($provider->resolveModel('bge-m3'))->toBe('BAAI/bge-m3')
        ->and($provider->resolveModel('baai/bge-m3'))->toBe('BAAI/bge-m3')
        ->and($provider->resolveModel('german-fast'))->toBe('Aleph-Alpha/Kolibri-1')
        ->and($provider->resolveModel('mistralai/Mistral-Large-Next'))->toBe('mistralai/Mistral-Large-Next');
});

it('safely handles secondary connections that omit the key array entry and fails pre-flight without network traffic', function () {
    Http::preventStrayRequests();

    config()->set('ai.providers.hetzner-secondary', [
        'driver' => 'hetzner',
        'url' => 'https://inference.hetzner.com/v1',
    ]);

    try {
        agent(instructions: 'Be brief.')->prompt('Hello', provider: 'hetzner-secondary');
    } finally {
        Http::assertNothingSent();
    }
})->throws(AiException::class, 'No Hetzner Inference Token configured');
