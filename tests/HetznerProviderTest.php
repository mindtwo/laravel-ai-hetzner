<?php

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Attributes\UseCheapestModel;
use Laravel\Ai\Attributes\UseSmartestModel;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Promptable;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Tools\Request as ToolRequest;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;
use Mindtwo\LaravelAiHetzner\HetznerOptions;

use function Laravel\Ai\agent;

beforeEach(function () {
    Http::preventStrayRequests();

    config()->set('ai.providers.hetzner', [
        'driver' => 'hetzner',
        'key' => 'htz-secret-token',
        'url' => 'https://inference.hetzner.com/v1/',
        'api' => 'chat',
        'headers' => [
            'X-App-Region' => 'eu-central',
            'X-Optional-Empty' => null,
        ],
        'options' => [
            'reasoning_effort' => 'medium',
            'seed' => 42,
        ],
        'models' => config('ai-hetzner.models'),
    ]);
});

function hetznerChatCompletion(string $content, array $extraMessage = [], array $extraUsage = []): array
{
    return [
        'id' => 'chatcmpl-htz-1',
        'model' => HetznerModel::Glm53Flash->value,
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => $content, ...$extraMessage],
            'finish_reason' => 'stop',
        ]],
        'usage' => [
            'prompt_tokens' => 120,
            'completion_tokens' => 24,
            ...$extraUsage,
        ],
    ];
}

it('sends chat completions with bearer auth, custom headers, default options, and prompt cache usage', function () {
    Http::fake([
        'inference.hetzner.com/v1/chat/completions' => Http::response(hetznerChatCompletion(
            'Guten Tag aus Nuernberg!',
            extraMessage: ['reasoning' => 'User asked for a German greeting.'],
            extraUsage: [
                'prompt_tokens_details' => ['cached_tokens' => 96, 'created_cache_tokens' => 16],
                'completion_tokens_details' => ['reasoning_tokens' => 12],
            ],
        )),
    ]);

    $response = agent(instructions: 'Reply in German.')->prompt('Hello!', provider: 'hetzner');

    expect($response->text)->toBe('Guten Tag aus Nuernberg!')
        ->and($response->usage->promptTokens)->toBe(120)
        ->and($response->usage->completionTokens)->toBe(24)
        ->and($response->usage->cacheWriteInputTokens)->toBe(16)
        ->and($response->usage->cacheReadInputTokens)->toBe(96)
        ->and($response->usage->reasoningTokens)->toBe(12);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://inference.hetzner.com/v1/chat/completions'
            && $request->header('Authorization') === ['Bearer htz-secret-token']
            && $request->header('X-App-Region') === ['eu-central']
            && ! $request->hasHeader('X-Optional-Empty')
            && $request['model'] === HetznerModel::Glm53Flash->value
            && $request['reasoning_effort'] === 'medium'
            && $request['seed'] === 42
            && ! array_key_exists('tools', $request->data())
            && ! array_key_exists('tool_choice', $request->data());
    });
});

it('routes cheapest and smartest tiers and supports disabling reasoning via withoutReasoning()', function () {
    Http::fake([
        'inference.hetzner.com/v1/chat/completions' => Http::response(hetznerChatCompletion('Kurz und knapp.')),
    ]);

    $cheapestAgent = new #[Provider('hetzner'), UseCheapestModel] class implements Agent, HasProviderOptions
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Antworte kurz.';
        }

        public function providerOptions(Lab|string $provider): array
        {
            return HetznerOptions::make()->withoutReasoning()->toArray();
        }
    };

    $smartestAgent = new #[Provider('hetzner'), UseSmartestModel] class implements Agent
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Think carefully.';
        }
    };

    $cheapestAgent->prompt('Hallo');
    $smartestAgent->prompt('Analyze');

    $recorded = Http::recorded();

    expect($recorded[0][0]['model'])->toBe(HetznerModel::Kolibri1->value)
        ->and($recorded[0][0]['reasoning_effort'])->toBe('none')
        ->and($recorded[0][0]['seed'])->toBe(42)
        ->and($recorded[1][0]['model'])->toBe(HetznerModel::Glm53->value)
        ->and($recorded[1][0]['reasoning_effort'])->toBe('medium');
});

it('streams sse text, delta reasoning tokens, and cached token usage', function () {
    $sse = implode("\n\n", [
        'data: '.json_encode(['id' => 'c-1', 'model' => HetznerModel::Glm53->value, 'choices' => [['index' => 0, 'delta' => ['reasoning' => 'Step 1...'], 'finish_reason' => null]]]),
        'data: '.json_encode(['id' => 'c-1', 'model' => HetznerModel::Glm53->value, 'choices' => [['index' => 0, 'delta' => ['content' => 'Hello '], 'finish_reason' => null]]]),
        'data: '.json_encode(['id' => 'c-1', 'model' => HetznerModel::Glm53->value, 'choices' => [['index' => 0, 'delta' => ['content' => 'EU!'], 'finish_reason' => 'stop']]]),
        'data: '.json_encode(['id' => 'c-1', 'model' => HetznerModel::Glm53->value, 'choices' => [], 'usage' => [
            'prompt_tokens' => 40,
            'completion_tokens' => 8,
            'prompt_tokens_details' => ['cached_tokens' => 32],
            'completion_tokens_details' => ['reasoning_tokens' => 5],
        ]]),
        'data: [DONE]',
    ])."\n\n";

    Http::fake([
        'inference.hetzner.com/v1/chat/completions' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream']),
    ]);

    $events = iterator_to_array(agent(instructions: 'Stream.')->stream('Hi', provider: 'hetzner'));

    $reasoningDeltas = array_values(array_filter($events, static fn ($e): bool => $e instanceof ReasoningDelta));
    $textDeltas = array_values(array_filter($events, static fn ($e): bool => $e instanceof TextDelta));
    $streamEnds = array_values(array_filter($events, static fn ($e): bool => $e instanceof StreamEnd));

    expect($reasoningDeltas)->toHaveCount(1)
        ->and($reasoningDeltas[0]->delta)->toBe('Step 1...')
        ->and(implode('', array_map(static fn (TextDelta $d): string => $d->delta, $textDeltas)))->toBe('Hello EU!')
        ->and($streamEnds[0]->usage->cacheReadInputTokens)->toBe(32)
        ->and($streamEnds[0]->usage->reasoningTokens)->toBe(5);
});

it('executes multi-step tool calls cleanly', function () {
    Http::fake([
        'inference.hetzner.com/v1/chat/completions' => Http::sequence()
            ->push([
                'id' => 'chatcmpl-tool-1',
                'model' => HetznerModel::Glm53Flash->value,
                'choices' => [[
                    'index' => 0,
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_dc_1',
                            'type' => 'function',
                            'function' => [
                                'name' => 'datacenter_status',
                                'arguments' => '{"location":"FSN1"}',
                            ],
                        ]],
                    ],
                    'finish_reason' => 'tool_calls',
                ]],
                'usage' => ['prompt_tokens' => 25, 'completion_tokens' => 10],
            ])
            ->push(hetznerChatCompletion('Falkenstein (FSN1) is operational.')),
    ]);

    $tool = new class implements Tool
    {
        public function name(): string
        {
            return 'datacenter_status';
        }

        public function description(): string
        {
            return 'Check Hetzner datacenter status.';
        }

        public function schema(JsonSchema $schema): array
        {
            return ['location' => $schema->string()->required()];
        }

        public function handle(ToolRequest $request): string
        {
            return $request['location'].': green';
        }
    };

    $agent = new #[Provider('hetzner')] class($tool) implements Agent, HasTools
    {
        use Promptable;

        public function __construct(private Tool $tool) {}

        public function instructions(): string
        {
            return 'Use tools to answer.';
        }

        public function tools(): iterable
        {
            return [$this->tool];
        }
    };

    $response = $agent->prompt('How is FSN1?');

    expect($response->text)->toBe('Falkenstein (FSN1) is operational.');
    Http::assertSentCount(2);
});

it('requests strict json_schema structured output without leaking openrouter flags', function () {
    Http::fake([
        'inference.hetzner.com/v1/chat/completions' => Http::response(hetznerChatCompletion('{"sentiment":"positive","score":9}')),
    ]);

    $response = agent(
        instructions: 'Classify sentiment.',
        schema: static fn (JsonSchema $schema): array => [
            'sentiment' => $schema->string()->required(),
            'score' => $schema->integer()->required(),
        ],
    )->prompt('Hetzner EU AI is super fast!', provider: 'hetzner');

    expect($response['sentiment'])->toBe('positive')
        ->and($response['score'])->toBe(9);

    Http::assertSent(static fn (Request $request): bool => data_get($request->data(), 'response_format.type') === 'json_schema'
        && data_get($request->data(), 'response_format.json_schema.strict') === true
        && ! array_key_exists('structured_outputs', $request->data()));
});

it('maps 429 per-minute rate limits to RateLimitedException', function () {
    Http::fake([
        'inference.hetzner.com/v1/chat/completions' => Http::response(
            ['error' => ['message' => 'Rate limit exceeded: 100 requests per minute']],
            429,
            ['Retry-After' => '12'],
        ),
    ]);

    agent(instructions: 'Brief.')->prompt('Hi', provider: 'hetzner');
})->throws(RateLimitedException::class);

it('maps 429 monthly consumption cap exhaustion to InsufficientCreditsException', function () {
    Http::fake([
        'inference.hetzner.com/v1/chat/completions' => Http::response(
            ['error' => ['message' => 'Monthly consumption cap of 10.00 EUR reached for this Inference Token.']],
            429,
        ),
    ]);

    agent(instructions: 'Brief.')->prompt('Hi', provider: 'hetzner');
})->throws(InsufficientCreditsException::class);

it('fails over cleanly on 504 gateway timeouts and maps 503 to ProviderOverloadedException', function () {
    config()->set('ai.providers.hetzner-backup', [
        'driver' => 'hetzner',
        'key' => 'htz-backup-token',
        'url' => 'https://backup.hetzner.test/v1',
        'models' => config('ai-hetzner.models'),
    ]);

    Http::fake([
        'inference.hetzner.com/v1/chat/completions' => Http::sequence()
            ->push('Gateway Timeout', 504)
            ->push('Service Unavailable', 503),
        'backup.hetzner.test/v1/chat/completions' => Http::response(hetznerChatCompletion('Answered by backup token!')),
    ]);

    $failoverResponse = agent(instructions: 'Brief.')->prompt('Hi', provider: ['hetzner', 'hetzner-backup']);
    expect($failoverResponse->text)->toBe('Answered by backup token!');

    expect(static fn () => agent(instructions: 'Brief.')->prompt('Hi', provider: 'hetzner'))
        ->toThrow(ProviderOverloadedException::class);
});

it('parses plain-text 401 errors from hetzner routing layer', function () {
    Http::fake([
        'inference.hetzner.com/v1/chat/completions' => Http::response('Unauthorized: invalid bearer token', 401),
    ]);

    agent(instructions: 'Brief.')->prompt('Hi', provider: 'hetzner');
})->throws(AiException::class, 'Unauthorized: invalid bearer token');

it('enriches 404 route errors and 400 non-multimodal model errors with actionable hints', function () {
    Http::fake([
        'inference.hetzner.com/v1/chat/completions' => Http::sequence()
            ->push(['error' => ['message' => 'route not found']], 404)
            ->push(['error' => ['message' => 'Aleph-Alpha/Kolibri-1 is not a multimodal model', 'code' => 400]], 400),
    ]);

    expect(static fn () => agent(instructions: 'Brief.')->prompt('Hi', provider: 'hetzner', model: 'BAAI/bge-m3'))
        ->toThrow(AiException::class, 'embedding model and can only be used with /v1/embeddings');

    expect(static fn () => agent(instructions: 'Brief.')->prompt('Hi', provider: 'hetzner', model: 'Aleph-Alpha/Kolibri-1'))
        ->toThrow(AiException::class, 'use zai-org/GLM-5.3-Flash for vision tasks');
});
