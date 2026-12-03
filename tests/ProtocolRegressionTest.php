<?php

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\FailoverableException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;
use Mindtwo\LaravelAiHetzner\Exceptions\HetznerRateLimitedException;
use Mindtwo\LaravelAiHetzner\Facades\Hetzner;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\RawSchema;

use function Laravel\Ai\agent;

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ai.providers.hetzner.key', 'test-token');
});

it('forwards sampling defaults and raw endpoint parameters for every text transport', function (string $mode, bool $stream) {
    config()->set('ai.providers.hetzner.api', $mode);
    config()->set('ai.providers.hetzner.options', ['top_p' => 0.4, 'temperature' => 0, 'max_tokens' => 256, 'seed' => 0]);
    Http::fake(['inference.hetzner.com/v1/*' => Http::response(compatibilityResponse($mode, false, $stream), 200, $stream ? ['Content-Type' => 'text/event-stream'] : [])]);
    $pending = Prism::text()->using('hetzner', HetznerModel::Glm53Flash->value)->withPrompt('0')->withProviderOptions(['metadata' => ['trace' => 'yes']]);
    $stream ? iterator_to_array($pending->asStream()) : $pending->asText();

    Http::assertSent(static function (Request $request) use ($mode): bool {
        $data = $request->data();

        return $data['top_p'] === 0.4 && $data['temperature'] === 0
            && $data[$mode === 'responses' ? 'max_output_tokens' : 'max_tokens'] === 256
            && $data['seed'] === 0 && $data['metadata']['trace'] === 'yes'
            && ! isset($data['api'], $data['attachments'], $data['schema']);
    });
})->with(['chat', 'responses', 'messages'])->with([false, true]);

it('honors explicit reasoning overrides and clears default thinking when disabled', function (string $mode) {
    config()->set('ai.providers.hetzner.api', $mode);
    config()->set('ai.providers.hetzner.options', ['reasoning_effort' => 'low', 'thinking' => ['enabled' => true, 'budgetTokens' => 4096]]);
    Http::fake(['inference.hetzner.com/v1/*' => Http::response(compatibilityResponse($mode, false, false))]);

    foreach ([['reasoning' => ['effort' => 'high']], ['reasoning_effort' => 'none']] as $options) {
        Prism::text()->using('hetzner', HetznerModel::Glm53Flash->value)->withPrompt('Hi')->withProviderOptions($options)->asText();
    }

    $first = Http::recorded()[0][0]->data();
    $second = Http::recorded()[1][0]->data();
    if ($mode === 'messages') {
        expect($first['thinking']['budget_tokens'])->toBe(8192)
            ->and($first['max_tokens'])->toBeGreaterThan(8192)
            ->and($second['thinking'])->toBe(['type' => 'disabled']);
    } else {
        expect(data_get($first, $mode === 'chat' ? 'reasoning_effort' : 'reasoning.effort'))->toBe('high')
            ->and(data_get($second, $mode === 'chat' ? 'reasoning_effort' : 'reasoning.effort'))->toBe('none');
    }
})->with(['chat', 'responses', 'messages']);

it('maps stop sequences and preserves an explicit thinking output limit', function () {
    config()->set('ai.providers.hetzner.api', 'messages');
    Http::fake(['inference.hetzner.com/v1/messages' => Http::response(compatibilityResponse('messages', false, false))]);
    Prism::text()->using('hetzner', HetznerModel::Glm53Flash->value)->withPrompt('Hi')->withMaxTokens(2048)
        ->withProviderOptions(['reasoning_effort' => 'high', 'stop' => ['END']])->asText();
    Http::assertSent(static fn (Request $r): bool => $r['max_tokens'] === 2048 && $r['thinking']['budget_tokens'] === 2047 && $r['stop_sequences'] === ['END']);
});

it('forwards json object and log probability options instead of dropping them', function (string $mode) {
    config()->set('ai.providers.hetzner.api', $mode);
    Http::fake(['inference.hetzner.com/v1/*' => Http::response(compatibilityResponse($mode, false, false))]);
    Prism::text()->using('hetzner', HetznerModel::Glm53Flash->value)->withPrompt('JSON')
        ->withProviderOptions(['response_format' => ['type' => 'json_object'], 'logprobs' => true, 'top_logprobs' => 2])->asText();
    Http::assertSent(static fn (Request $r): bool => data_get($r->data(), $mode === 'chat' ? 'response_format.type' : 'text.format.type') === 'json_object'
        && $r['logprobs'] === true && $r['top_logprobs'] === 2);
})->with(['chat', 'responses']);

it('keeps structured Messages tools and ignores Anthropic beta configuration', function () {
    config()->set('ai.providers.hetzner.api', 'messages');
    config()->set('prism.providers.anthropic.anthropic_beta', 'structured-outputs-2025-11-13');
    $final = compatibilityResponse('messages', false, false);
    $final['content'][0]['text'] = '{"answer":"done"}';
    Http::fake(['inference.hetzner.com/v1/messages' => Http::sequence()
        ->push(compatibilityResponse('messages', true, false))->push($final)]);
    $tool = compatibilityTool()->withoutApproval();
    $response = agent(instructions: 'Use lookup.', tools: [$tool], schema: fn (JsonSchema $schema) => ['answer' => $schema->string()->required()])->prompt('Find zero.', provider: 'hetzner');
    expect($response['answer'])->toBe('done')->and($tool->calls)->toBe(1);
    Http::assertSent(static fn (Request $r): bool => data_get($r->data(), 'tools.0.name') === 'lookup' && ! isset($r['output_format']));
});

it('preserves zero text and omits empty text beside images', function () {
    Http::fake(['inference.hetzner.com/v1/chat/completions' => Http::response(compatibilityResponse('chat', false, false))]);
    agent()->prompt('0', provider: 'hetzner');
    expect(data_get(Http::recorded()[0][0]->data(), 'messages.0.content.0.text'))->toBe('0');
    agent()->prompt('', [Image::fromBase64('eA==', 'image/png')], provider: 'hetzner');
    expect(data_get(Http::recorded()[1][0]->data(), 'messages.0.content'))->toHaveCount(1);
});

it('keeps HTTP status and cause and classifies financial caps narrowly', function (int $status, string $message, string $expected) {
    Http::fake(['inference.hetzner.com/v1/chat/completions' => Http::response(['error' => ['message' => $message]], $status)]);
    try {
        agent()->prompt('Hi', provider: 'hetzner');
        test()->fail('Expected an exception.');
    } catch (AiException $e) {
        expect($e)->toBeInstanceOf($expected)->and($e->getCode())->toBe($status)
            ->and($e->getPrevious()->getPrevious())->toBeInstanceOf(RequestException::class)
            ->and($e->getMessage())->toContain($message);
        if ($status === 403) {
            expect($e)->not->toBeInstanceOf(FailoverableException::class);
        }
    }
})->with([
    [403, 'Insufficient permissions for billing data', AiException::class],
    [429, 'Per-minute token quota exceeded', RateLimitedException::class],
    [429, 'Monthly consumption cap reached', InsufficientCreditsException::class],
    [402, 'Payment required', InsufficientCreditsException::class],
    [413, 'Payload too large', AiException::class],
    [504, 'Gateway timeout', ProviderOverloadedException::class],
]);

it('exposes numeric and date Retry-After without sleeping', function (bool $date) {
    $retry = $date ? gmdate('D, d M Y H:i:s \G\M\T', time() + 120) : '12';
    Http::fake(['inference.hetzner.com/v1/chat/completions' => Http::response('RPM limit', 429, ['Retry-After' => $retry])]);
    try {
        agent()->prompt('Hi', provider: 'hetzner');
        test()->fail('Expected a rate limit exception.');
    } catch (HetznerRateLimitedException $e) {
        expect($e->retryAfter)->toBeGreaterThanOrEqual($date ? 115 : 12)->toBeLessThanOrEqual($date ? 120 : 12);
    }
})->with([false, true]);

it('fails over on network connection errors for prompts and streams', function (bool $stream) {
    config()->set('ai.providers.backup', ['driver' => 'hetzner', 'key' => 'backup', 'url' => 'https://backup.test/v1']);
    Http::fake([
        'inference.hetzner.com/v1/*' => fn () => throw new ConnectionException('offline'),
        'backup.test/v1/*' => Http::response(compatibilityResponse('chat', false, $stream), 200, $stream ? ['Content-Type' => 'text/event-stream'] : []),
    ]);
    if ($stream) {
        $events = collect(iterator_to_array(agent()->stream('Hi', provider: ['hetzner', 'backup'])));
        expect(TextDelta::combine($events))->toBe('done');
    } else {
        expect(agent()->prompt('Hi', provider: ['hetzner', 'backup'])->text)->toBe('done');
    }
})->with([false, true]);

it('rejects redirects before following them for inference and client utilities', function (int $status) {
    Http::fake(['inference.hetzner.com/v1/*' => Http::response('', $status, ['Location' => 'https://elsewhere.test/'])]);
    expect(fn () => agent()->prompt('Hi', provider: 'hetzner'))->toThrow(AiException::class, 'unexpectedly redirected');
    expect(fn () => Hetzner::models())->toThrow(AiException::class, 'unexpectedly redirected');
    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'elsewhere.test'));
})->with([301, 302]);

it('includes cached input tokens consistently in SDK usage totals', function (string $mode, bool $stream) {
    config()->set('ai.providers.hetzner.api', $mode);
    if ($stream) {
        $body = compatibilityResponse($mode, false, true);
        $body = str_replace('"input_tokens":10', '"input_tokens":10,"cache_read_input_tokens":3', $body);
        // Responses reports cached input as a subset, while Messages reports it separately.
        if ($mode === 'responses') {
            $body = str_replace('"output_tokens":2', '"output_tokens":2,"input_tokens_details":{"cached_tokens":3}', $body);
        }
    } else {
        $body = compatibilityResponse($mode, false, false);
        if ($mode === 'responses') {
            $body['usage']['input_tokens_details']['cached_tokens'] = 3;
        } else {
            $body['usage']['cache_read_input_tokens'] = 3;
        }
    }
    Http::fake(['inference.hetzner.com/v1/*' => Http::response($body, 200, $stream ? ['Content-Type' => 'text/event-stream'] : [])]);
    $usage = $stream
        ? collect(iterator_to_array(agent()->stream('Hi', provider: 'hetzner')))->whereInstanceOf(StreamEnd::class)->first()->usage
        : agent()->prompt('Hi', provider: 'hetzner')->usage;
    expect($usage->inputTokens)->toBe($mode === 'messages' ? 13 : 10)->and($usage->cacheReadInputTokens)->toBe(3);
    if ($mode === 'messages') {
        expect($usage->reasoningTokens)->toBeNull();
    }
})->with(['responses', 'messages'])->with([false, true]);

it('reports soft error payloads with the actual provider message', function () {
    Http::fake(['inference.hetzner.com/v1/chat/completions' => Http::response(['error' => ['message' => ['temporarily', 'unavailable']]])]);
    expect(fn () => agent()->prompt('Hi', provider: 'hetzner'))->toThrow(AiException::class, 'temporarily, unavailable');
});

it('preserves sampling and raw parameters for structured output on every protocol', function (string $mode) {
    config()->set('ai.providers.hetzner.api', $mode);
    config()->set('ai.providers.hetzner.options', ['top_p' => 0.3, 'temperature' => 0, 'max_tokens' => 128]);
    $body = compatibilityResponse($mode, false, false);
    match ($mode) {
        'chat' => $body['choices'][0]['message']['content'] = '{"answer":"ok"}',
        'responses' => $body['output'][0]['content'][0]['text'] = '{"answer":"ok"}',
        'messages' => $body['content'][0]['text'] = '{"answer":"ok"}',
    };
    Http::fake(['inference.hetzner.com/v1/*' => Http::response($body)]);
    $response = Prism::structured()->using('hetzner', HetznerModel::Glm53Flash->value)
        ->withSchema(new RawSchema('answer', ['type' => 'object', 'properties' => ['answer' => ['type' => 'string']], 'required' => ['answer']]))
        ->withPrompt('JSON')->withProviderOptions(['metadata' => ['trace' => 'yes']])->asStructured();
    expect($response->structured['answer'])->toBe('ok');
    Http::assertSent(static fn (Request $r): bool => $r['top_p'] === 0.3 && $r['temperature'] === 0
        && $r[$mode === 'responses' ? 'max_output_tokens' : 'max_tokens'] === 128
        && $r['metadata']['trace'] === 'yes' && ! isset($r['schema']));
})->with(['chat', 'responses', 'messages']);
