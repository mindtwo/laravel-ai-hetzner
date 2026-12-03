<?php

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolApprovalRequest;
use Laravel\Ai\Streaming\Events\ToolResult;
use Laravel\Ai\Tools\Request;

use function Laravel\Ai\agent;

function compatibilityTool(): Tool
{
    return new class implements Approvable, Tool
    {
        use InteractsWithApprovals;

        public int $calls = 0;

        public function name(): string
        {
            return 'lookup';
        }

        public function description(): string
        {
            return 'Look up a value.';
        }

        public function schema(JsonSchema $schema): array
        {
            return ['value' => $schema->string()->required()];
        }

        public function handle(Request $request): string
        {
            $this->calls++;

            return 'found: '.$request['value'];
        }
    };
}

function compatibilityResponse(string $mode, bool $tool, bool $stream): array|string
{
    $arguments = '{"value":"zero"}';

    if (! $stream) {
        return match ($mode) {
            'chat' => [
                'id' => 'chat-1', 'model' => 'zai-org/GLM-5.3-Flash',
                'choices' => [['message' => $tool
                    ? ['content' => '', 'tool_calls' => [['id' => 'call-1', 'type' => 'function', 'function' => ['name' => 'lookup', 'arguments' => $arguments]]]]
                    : ['content' => 'done'], 'finish_reason' => $tool ? 'tool_calls' : 'stop']],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2],
            ],
            'responses' => [
                'id' => 'resp-1', 'model' => 'zai-org/GLM-5.3-Flash', 'status' => 'completed',
                'output' => [$tool
                    ? ['id' => 'fc-1', 'status' => 'completed', 'type' => 'function_call', 'call_id' => 'call-1', 'name' => 'lookup', 'arguments' => $arguments]
                    : ['id' => 'msg-1', 'status' => 'completed', 'type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
            ],
            'messages' => [
                'id' => 'msg-1', 'type' => 'message', 'role' => 'assistant', 'model' => 'zai-org/GLM-5.3-Flash',
                'content' => [$tool
                    ? ['type' => 'tool_use', 'id' => 'call-1', 'name' => 'lookup', 'input' => ['value' => 'zero']]
                    : ['type' => 'text', 'text' => 'done']],
                'stop_reason' => $tool ? 'tool_use' : 'end_turn',
                'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
            ],
        };
    }

    $events = match ($mode) {
        'chat' => [
            ['id' => 'chat-1', 'model' => 'zai-org/GLM-5.3-Flash', 'choices' => [['index' => 0, 'delta' => $tool
                ? ['tool_calls' => [['index' => 0, 'id' => 'call-1', 'type' => 'function', 'function' => ['name' => 'lookup', 'arguments' => $arguments]]]]
                : ['content' => 'done'], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => $tool ? 'tool_calls' : 'stop']]],
            ['choices' => [], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2]],
        ],
        'responses' => [
            ['type' => 'response.created', 'response' => ['id' => 'resp-1', 'model' => 'zai-org/GLM-5.3-Flash']],
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => $tool
                ? ['type' => 'function_call', 'id' => 'fc-1', 'call_id' => 'call-1', 'name' => 'lookup', 'arguments' => '']
                : ['type' => 'message', 'id' => 'msg-1', 'role' => 'assistant']],
            $tool
                ? ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc-1', 'output_index' => 0, 'delta' => $arguments]
                : ['type' => 'response.output_text.delta', 'item_id' => 'msg-1', 'output_index' => 0, 'delta' => 'done'],
            $tool ? ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc-1', 'arguments' => $arguments] : ['type' => 'response.output_text.done', 'item_id' => 'msg-1', 'text' => 'done'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $tool
                ? ['type' => 'function_call', 'id' => 'fc-1', 'call_id' => 'call-1', 'name' => 'lookup', 'arguments' => $arguments]
                : ['type' => 'message', 'id' => 'msg-1', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done']]]],
            ['type' => 'response.completed', 'response' => ['id' => 'resp-1', 'status' => 'completed', 'usage' => ['input_tokens' => 10, 'output_tokens' => 2]]],
        ],
        'messages' => [
            ['type' => 'message_start', 'message' => ['id' => 'msg-1', 'model' => 'zai-org/GLM-5.3-Flash', 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => $tool
                ? ['type' => 'tool_use', 'id' => 'call-1', 'name' => 'lookup', 'input' => []]
                : ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => $tool
                ? ['type' => 'input_json_delta', 'partial_json' => $arguments]
                : ['type' => 'text_delta', 'text' => 'done']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $tool ? 'tool_use' : 'end_turn'], 'usage' => ['output_tokens' => 2]],
            ['type' => 'message_stop'],
        ],
    };

    return implode("\n\n", array_map(static fn (array $event): string => 'data: '.json_encode($event), $events))."\n\n";
}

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
