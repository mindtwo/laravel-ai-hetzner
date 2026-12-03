# Wire Protocols and Options

The Hetzner Inference API exposes three generation wire protocols on `https://inference.hetzner.com/v1`. `mindtwo/laravel-ai-hetzner` supports all three natively and normalizes reasoning, authentication, and structured output across them.

## Choosing a wire protocol

| `ApiMode` | Config value | Endpoint | Authentication | Best suited for |
|:----------|:-------------|:---------|:---------------|:----------------|
| `ApiMode::Chat` | `chat` (default) | `POST /v1/chat/completions` | `Authorization: Bearer <token>` | General chat, streaming, tool calling, vision, `json_schema` / `json_object`, `seed`, `logprobs`, `reasoning_effort` |
| `ApiMode::Responses` | `responses` | `POST /v1/responses` | `Authorization: Bearer <token>` | OpenAI Responses workflows, structured `reasoning` output items, `reasoning.effort` |
| `ApiMode::Messages` | `messages` | `POST /v1/messages` | `Authorization: Bearer <token>` + `anthropic-version` | Anthropic Messages workflows and token-budgeted `thinking` blocks |

### Why stock OpenAI and Anthropic drivers fail against Hetzner

1. **Anthropic `x-api-key` rejection**: Hetzner's `/v1/messages` endpoint requires `Authorization: Bearer <token>` and rejects Anthropic's native `x-api-key` header. `ApiMode::Messages` authenticates via Bearer token automatically.
2. **OpenAI `gpt-*` structured mode check**: Prism's stock OpenAI `/v1/responses` handler restricts `json_schema` structured mode to hard-coded `gpt-*` and `o*` names. `ResponsesStructured` unlocks native `json_schema` output for all Hetzner open-weight models (`zai-org/GLM-5.3`, `zai-org/GLM-5.3-Flash`, `Aleph-Alpha/Kolibri-1`).
3. **Empty `tools: []` payloads**: Empty tool arrays are omitted on every protocol so strict server validators never return `400 Bad Request`.

## Fluent `HetznerOptions` builder

Implement `Laravel\Ai\Contracts\HasProviderOptions` on an agent and use `Mindtwo\LaravelAiHetzner\HetznerOptions` to build options with full IDE autocompletion:

```php
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;
use Mindtwo\LaravelAiHetzner\Attachments\PdfMode;
use Mindtwo\LaravelAiHetzner\Enums\ReasoningEffort;
use Mindtwo\LaravelAiHetzner\HetznerOptions;

#[Provider('hetzner')]
class ContractAnalysisAgent implements Agent, HasProviderOptions
{
    use Promptable;

    public function instructions(): string
    {
        return 'Extract termination clauses and notice periods.';
    }

    public function providerOptions(Lab|string $provider): array
    {
        return $provider === 'hetzner'
            ? HetznerOptions::make()
                ->usingChatCompletions()
                ->reasoningEffort(ReasoningEffort::High)
                ->seed(42)
                ->stop(['</analysis>'])
                ->pdfMode(PdfMode::Both, maxPages: 25)
                ->toArray()
            : [];
    }
}
```

### `HetznerOptions` method reference

| Method | Effect |
|:-------|:-------|
| `api(ApiMode\|string $mode)` | Switch wire protocol (`chat`, `responses`, or `messages`) for this agent |
| `usingChatCompletions()` | Alias for `api(ApiMode::Chat)` |
| `usingResponsesApi()` | Alias for `api(ApiMode::Responses)` |
| `usingMessagesApi()` | Alias for `api(ApiMode::Messages)` |
| `reasoningEffort(ReasoningEffort\|string $effort)` | Set `none`, `low`, `medium`, or `high`; normalized automatically to the active wire protocol |
| `withoutReasoning()` | Disable chain-of-thought reasoning (`reasoning_effort: "none"`) for low-latency answers |
| `thinking(int $budgetTokens = 2048)` | Enable Anthropic-style extended thinking budget when using `messages` mode |
| `seed(int $seed)` | Request reproducible Chat Completions (supported by `GLM-5.3`, `GLM-5.3-Flash`, and `Kolibri-1`) |
| `stop(string\|array $stop)` | Set custom stop sequences (`stop_sequences` on `messages`) |
| `topP(float $topP)` | Set nucleus sampling probability |
| `logprobs(bool $enabled = true, ?int $topLogprobs = null)` | Return token log-probabilities on `/v1/chat/completions` |
| `jsonObject()` | Set JSON object output on `chat` or `responses`; use `HasStructuredOutput` on `messages` |
| `pdfMode(PdfMode\|string $mode, ?int $maxPages, ?int $dpi, ?string $renderer)` | Override PDF conversion settings for this agent without leaking `attachments` into the API body |
| `inlineRemoteImages(bool $inline = true)` | Enable or disable automatic base64 inlining of remote `Image::fromUrl()` links |
| `with(string $key, mixed $value)` | Forward raw parameters for the selected endpoint; the caller must use fields supported by that endpoint |

## Cross-protocol reasoning normalization

When `HETZNER_AI_REASONING_EFFORT` or `HetznerOptions::make()->reasoningEffort(...)` is set, the driver translates the parameter to match the target endpoint:

| Active `ApiMode` | Sent request parameter | Response field parsed |
|:-----------------|:-----------------------|:----------------------|
| `chat` | `"reasoning_effort": "none"\|"low"\|"medium"\|"high"` | `choices[0].message.reasoning` (`choices[0].delta.reasoning` when streaming) |
| `responses` | `"reasoning": {"effort": "none"\|"low"\|"medium"\|"high"}` | Output item with `"type": "reasoning"` |
| `messages` | `"thinking": {"type": "enabled", "budget_tokens": 1024\|4096\|8192}` | Content block with `"type": "thinking"` |

All three chat models (`zai-org/GLM-5.3`, `zai-org/GLM-5.3-Flash`, and `Aleph-Alpha/Kolibri-1`) reason by default on Hetzner. When setting tight `#[MaxTokens]` budgets for short classifications or extractions on `Kolibri-1`, call `->withoutReasoning()` (`reasoning_effort: "none"`) so tokens are not spent on internal chain-of-thought steps.

`withoutReasoning()` sends `thinking: {"type": "disabled"}` in `messages` mode, including when a connection has default thinking enabled. Enabled thinking reserves room for output: defaults grow `max_tokens` beyond the budget; an explicit output limit clamps the thinking budget. Limits at or below 1024 require reasoning to be disabled.

Sampling (`top_p`, `temperature`, token limits) and raw provider parameters survive transport mapping. Raw `seed` / `logprobs` controls are forwarded, but their documented support is on Chat Completions; other endpoints may reject those fields. `jsonObject()` maps to `text.format` on Responses and is not supported on Messages. Package-only controls (`api`, `attachments`, `schema`, `use_tool_calling`) are removed before transmission. Agent options override equivalent connection defaults, including alternate reasoning syntax.

## Prompt caching and usage telemetry

Prompt caching is always active on Hetzner's Inference API under its zero-data-retention policy (transient GPU KV-cache states expire automatically and are billed at discounted cached-input rates). Cached input token counts are mapped onto `$response->usage` and streaming `StreamEnd` events on all three protocols. `inputTokens` includes cache reads and writes. Reasoning token counts are mapped when reported; Messages does not report a separate reasoning-token count and returns `null`, even when thinking text is present:

```php
$response = (new ContractAnalysisAgent)->prompt($clauseText);

$response->usage->inputTokens;          // Input tokens
$response->usage->outputTokens;      // Output tokens
$response->usage->cacheReadInputTokens;  // Cached input tokens (cached_tokens / cache_read_input_tokens)
$response->usage->reasoningTokens;       // Reasoning tokens consumed
```

## Streaming, tool calling, and structured outputs

Streaming, multi-step function calling (`Laravel\Ai\Contracts\HasTools`), and JSON Schema structured outputs (`Laravel\Ai\Contracts\HasStructuredOutput` or `agent(schema: ...)`) work identically to first-party Laravel AI providers:

```php
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\TextDelta;

use function Laravel\Ai\agent;

// Structured JSON Schema output:
$extraction = agent(
    instructions: 'Extract invoice metadata.',
    schema: fn (JsonSchema $schema) => [
        'invoice_number' => $schema->string()->required(),
        'gross_total_eur' => $schema->number()->required(),
    ],
)->prompt($invoiceText, provider: 'hetzner');

// Streaming reasoning + text deltas:
foreach (agent('Think carefully.')->stream('Design a retry strategy.', provider: 'hetzner', model: 'glm') as $event) {
    if ($event instanceof ReasoningDelta) {
        // Incremental reasoning token delta
    }

    if ($event instanceof TextDelta) {
        echo $event->delta;
    }
}
```
