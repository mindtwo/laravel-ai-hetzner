<?php

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Ai;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;
use Mindtwo\LaravelAiHetzner\Enums\ReasoningEffort;
use Mindtwo\LaravelAiHetzner\HetznerOptions;

use function Laravel\Ai\agent;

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

it('supports the openai responses api mode with reasoning.effort normalization and structured json_schema', function () {
    Http::fake([
        'inference.hetzner.com/v1/responses' => Http::response([
            'id' => 'resp_htz_1',
            'model' => HetznerModel::Glm53->value,
            'status' => 'completed',
            'output' => [
                [
                    'type' => 'reasoning',
                    'id' => 'rs_1',
                    'summary' => [['type' => 'summary_text', 'text' => 'Evaluated compliance.']],
                ],
                [
                    'type' => 'message',
                    'id' => 'msg_1',
                    'status' => 'completed',
                    'role' => 'assistant',
                    'content' => [['type' => 'output_text', 'text' => '{"gdpr":true}']],
                ],
            ],
            'usage' => [
                'input_tokens' => 100,
                'output_tokens' => 15,
                'input_tokens_details' => ['cached_tokens' => 60],
                'output_tokens_details' => ['reasoning_tokens' => 9],
            ],
        ]),
    ]);

    $agent = new class implements Agent, HasProviderOptions, HasStructuredOutput
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Check GDPR compliance.';
        }

        public function schema(JsonSchema $schema): array
        {
            return ['gdpr' => $schema->boolean()->required()];
        }

        public function providerOptions(Lab|string $provider): array
        {
            return HetznerOptions::make()
                ->usingResponsesApi()
                ->reasoningEffort(ReasoningEffort::High)
                ->seed(7)
                ->toArray();
        }
    };

    $response = $agent->prompt('Hosted in Falkenstein', provider: 'hetzner', model: 'glm');

    expect($response['gdpr'])->toBeTrue()
        ->and($response->usage->cacheReadInputTokens)->toBe(60)
        ->and($response->usage->reasoningTokens)->toBe(9);

    Http::assertSent(static function (Request $request): bool {
        $data = $request->data();

        return $request->url() === 'https://inference.hetzner.com/v1/responses'
            && $request->header('Authorization') === ['Bearer htz-secret-token']
            && $data['model'] === HetznerModel::Glm53->value
            && $data['reasoning'] === ['effort' => 'high']
            && $data['seed'] === 7
            && data_get($data, 'text.format.type') === 'json_schema'
            && ! array_key_exists('reasoning_effort', $data)
            && ! array_key_exists('api', $data)
            && ! array_key_exists('tools', $data);
    });
});

it('supports the anthropic messages api mode using bearer auth instead of x-api-key', function () {
    config()->set('ai.providers.hetzner.api', 'messages');
    config()->set('ai.providers.hetzner.options', ['reasoning_effort' => 'high']);

    Http::fake([
        'inference.hetzner.com/v1/messages' => Http::response([
            'id' => 'msg_htz_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => HetznerModel::Glm53Flash->value,
            'content' => [
                ['type' => 'thinking', 'thinking' => 'Thinking in German...'],
                ['type' => 'text', 'text' => 'Willkommen bei Hetzner AI!'],
            ],
            'stop_reason' => 'end_turn',
            'usage' => [
                'input_tokens' => 45,
                'output_tokens' => 12,
                'cache_read_input_tokens' => 30,
            ],
        ]),
    ]);

    $response = agent(instructions: 'Sei freundlich.')->prompt('Hallo!', provider: 'hetzner');

    expect($response->text)->toBe('Willkommen bei Hetzner AI!')
        ->and($response->usage->cacheReadInputTokens)->toBe(30);

    Http::assertSent(static function (Request $request): bool {
        $data = $request->data();

        return $request->url() === 'https://inference.hetzner.com/v1/messages'
            && $request->header('Authorization') === ['Bearer htz-secret-token']
            && $request->header('anthropic-version') === ['2023-06-01']
            && ! $request->hasHeader('x-api-key')
            && $data['thinking'] === ['type' => 'enabled', 'budget_tokens' => 8192]
            && $data['max_tokens'] > $data['thinking']['budget_tokens']
            && ! array_key_exists('reasoning_effort', $data);
    });
});

it('supports structured output and streaming across responses and messages wire protocols', function () {
    // Structured output on Anthropic Messages endpoint via JSON mode (avoids Hetzner's 400 on forced named tool_choice)
    config()->set('ai.providers.hetzner.api', 'messages');

    Http::fake([
        'inference.hetzner.com/v1/messages' => Http::sequence()
            ->push([
                'id' => 'msg_struct_1',
                'type' => 'message',
                'role' => 'assistant',
                'model' => HetznerModel::Glm53Flash->value,
                'content' => [[
                    'type' => 'text',
                    'text' => '{"approved":true}',
                ]],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 30, 'output_tokens' => 10],
            ])
            ->push(implode("\n", [
                'event: message_start',
                'data: {"type":"message_start","message":{"id":"msg_s1","model":"zai-org/GLM-5.3-Flash","usage":{"input_tokens":10,"output_tokens":0}}}',
                '',
                'event: content_block_start',
                'data: {"type":"content_block_start","index":0,"content_block":{"type":"text","text":""}}',
                '',
                'event: content_block_delta',
                'data: {"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"Streamed via Messages"}}',
                '',
                'event: content_block_stop',
                'data: {"type":"content_block_stop","index":0}',
                '',
                'event: message_delta',
                'data: {"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"output_tokens":4}}',
                '',
                'event: message_stop',
                'data: {"type":"message_stop"}',
                '',
            ]), 200, ['Content-Type' => 'text/event-stream']),
        'inference.hetzner.com/v1/responses' => Http::response(implode("\n\n", [
            'data: {"type":"response.created","response":{"id":"resp_s1","model":"zai-org/GLM-5.3-Flash"}}',
            'data: {"type":"response.output_text.delta","delta":"Streamed via Responses"}',
            'data: {"type":"response.completed","response":{"id":"resp_s1","status":"completed","usage":{"input_tokens":8,"output_tokens":3}}}',
        ])."\n\n", 200, ['Content-Type' => 'text/event-stream']),
    ]);

    $structured = agent(
        instructions: 'Approve.',
        schema: static fn (JsonSchema $schema): array => ['approved' => $schema->boolean()->required()],
    )->prompt('Check', provider: 'hetzner');

    expect($structured['approved'])->toBeTrue();

    $messagesStream = iterator_to_array(agent(instructions: 'Stream.')->stream('Hi', provider: 'hetzner'));
    expect($messagesStream)->not->toBeEmpty();

    config()->set('ai.providers.hetzner.api', 'responses');
    Ai::forgetInstance('hetzner');

    $responsesStream = iterator_to_array(agent(instructions: 'Stream.')->stream('Hi', provider: 'hetzner'));
    expect($responsesStream)->not->toBeEmpty();
});
