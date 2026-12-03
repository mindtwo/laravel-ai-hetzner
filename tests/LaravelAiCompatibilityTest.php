<?php

use Illuminate\Support\Facades\Http;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolApprovalRequest;
use Laravel\Ai\Streaming\Events\ToolResult;

use function Laravel\Ai\agent;

it('delegates tool execution to the SDK exactly once per call', function (string $mode, bool $stream) {
    Http::preventStrayRequests();
    config()->set('ai.providers.hetzner.api', $mode);
    config()->set('ai.providers.hetzner.key', 'test-token');
    $endpoint = match ($mode) {
        'chat' => 'chat/completions', 'responses' => 'responses', 'messages' => 'messages',
    };

    Http::fake([
        'inference.hetzner.com/v1/'.$endpoint => Http::sequence()
            ->push(compatibilityResponse($mode, true, $stream), 200, $stream ? ['Content-Type' => 'text/event-stream'] : [])
            ->push(compatibilityResponse($mode, false, $stream), 200, $stream ? ['Content-Type' => 'text/event-stream'] : []),
    ]);

    $tool = compatibilityTool()->withoutApproval();
    $agent = agent(instructions: 'Use lookup.', tools: [$tool]);

    if ($stream) {
        $events = collect(iterator_to_array($agent->stream('Find zero.', provider: 'hetzner')));
        expect(TextDelta::combine($events))->toBe('done')
            ->and($events->whereInstanceOf(ToolResult::class))->toHaveCount(1)
            ->and($events->whereInstanceOf(ToolResult::class)->first()->toolResult->result)->toBe('found: zero')
            ->and($events->whereInstanceOf(StreamEnd::class))->toHaveCount(1)
            ->and($events->whereInstanceOf(StreamEnd::class)->first()->usage->inputTokens)->toBe(20);
    } else {
        $response = $agent->prompt('Find zero.', provider: 'hetzner');
        expect($response->text)->toBe('done')
            ->and($response->toolResults)->toHaveCount(1)
            ->and($response->toolResults->first()->result)->toBe('found: zero')
            ->and($response->usage->inputTokens)->toBe(20);
    }

    expect($tool->calls)->toBe(1);
    Http::assertSentCount(2);
    expect(json_encode(Http::recorded()[1][0]->data()))->toContain('found: zero');
})->with(['chat', 'responses', 'messages'])->with([false, true]);

it('leaves approval-required tools unexecuted', function (bool $stream) {
    Http::preventStrayRequests();
    config()->set('ai.providers.hetzner.key', 'test-token');
    Http::fake([
        'inference.hetzner.com/v1/chat/completions' => Http::response(compatibilityResponse('chat', true, $stream), 200, $stream ? ['Content-Type' => 'text/event-stream'] : []),
    ]);

    $tool = compatibilityTool()->requireApproval('Check before lookup.');
    $agent = agent(instructions: 'Use lookup.', tools: [$tool]);
    if ($stream) {
        $events = collect(iterator_to_array($agent->stream('Find zero.', provider: 'hetzner')));
        expect($events->whereInstanceOf(ToolApprovalRequest::class))->toHaveCount(1);
    } else {
        expect($agent->prompt('Find zero.', provider: 'hetzner')->hasPendingApprovals())->toBeTrue();
    }

    expect($tool->calls)->toBe(0);
    Http::assertSentCount(1);
})->with([false, true]);
