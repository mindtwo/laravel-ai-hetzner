# Client, Failover, and Operations

Beyond the Laravel AI SDK agent and embeddings APIs, `mindtwo/laravel-ai-hetzner` ships the `Hetzner` facade (`Mindtwo\LaravelAiHetzner\Facades\Hetzner`) and the `hetzner:status` Artisan command for live model discovery, server-side token counting, and operational health checks.

## `Hetzner` facade reference

```php
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;
use Mindtwo\LaravelAiHetzner\Facades\Hetzner;

// 1. Non-throwing reachability & token check (`GET /v1/models`):
if (Hetzner::health()) {
    // Token is valid and inference.hetzner.com is reachable
}

// 2. Live model catalog enriched with canonical IDs, context windows, and capabilities:
$models = Hetzner::models();             // Collection<int, ModelInfo> (all raw entries, including aliases)
$unique = Hetzner::uniqueModels();       // Collection<int, ModelInfo> (deduplicated by canonical ID)

foreach ($models as $model) {
    $model->id;                // e.g. "z-ai/glm-5.3-flash"
    $model->canonicalId;       // e.g. "zai-org/GLM-5.3-Flash"
    $model->contextWindow;     // e.g. 1048576
    $model->supportsVision;    // true
    $model->supportsReasoning; // true
    $model->isEmbedding;       // false
}

// 3. Verify whether a model is enabled for your Inference Token (matches primary & secondary IDs):
Hetzner::hasModel(HetznerModel::Glm53Flash); // bool
Hetzner::hasModel('kolibri');                // bool

// 4. Inspect context window size:
Hetzner::contextWindow('glm');     // 1048576
Hetzner::contextWindow('kolibri'); // 262144
```

### Server-side token counting (`POST /v1/messages/count_tokens`)

Count exact input tokens—including system instructions and multi-turn chat histories—without generating a completion:

```php
use Mindtwo\LaravelAiHetzner\Facades\Hetzner;

$count = Hetzner::countTokens(
    input: [
        ['role' => 'user', 'content' => $largeTranscript],
    ],
    instructions: 'Summarize the transcript in bullet points.',
    model: 'kolibri',
);

$count->inputTokens;   // Exact input token count from Hetzner
$count->contextWindow; // 262144
$count->remaining();   // Remaining tokens in the context window
$count->fits(reserve: 8_000); // Whether 8,000 output tokens still fit

// Shorthand boolean check:
if (! Hetzner::fits($largeTranscript, reserve: 8_000, model: 'kolibri')) {
    // Switch from Kolibri 1 (262k) to GLM 5.3 Flash (1M context window)
}
```

### Working with multiple connections

```php
Hetzner::connection('hetzner-batch')->health();
Hetzner::connection('hetzner-batch')->countTokens($text);
```

## CLI diagnostics (`hetzner:status`)

Run `hetzner:status` locally, during deployments, or in CI pipelines:

```bash
php artisan hetzner:status
php artisan hetzner:status hetzner-batch
```

The command verifies:
1. Whether an Inference Token is configured.
2. Whether `GET /v1/models` responds with `200 OK`.
3. Which models are currently served for the token (resolving secondary IDs like `z-ai/glm-5.3-flash` and `baai/bge-m3` to their canonical catalog entries and context windows).
4. Whether the connection's default text and embedding models are served.
5. Whether PDF tooling (`smalot/pdfparser`, `pdftoppm`, and `ext-imagick` + Ghostscript) is available.

It exits with status code `0` when healthy and the default text model is served, and `1` otherwise.

## Platform limits, HTTP errors, and failover semantics

Hetzner enforces the following platform limits per Inference Token (configurable or expandable in the Hetzner Console):

- **Rate limit**: 100 requests per minute (RPM) per model per Inference Token by default.
- **Monthly consumption cap**: EUR 1 to EUR 20,000 per calendar month (default EUR 10 excl. VAT per token).
- **Request payload size**: 32 MiB maximum.
- **Request duration**: 300 seconds maximum before HTTP `504`.

`mindtwo/laravel-ai-hetzner` parses **both** JSON error payloads and plain-text routing/proxy responses and maps them onto Laravel AI SDK exceptions with deliberate failover behavior:

| HTTP status | Cause on Hetzner | Exception thrown | Triggers provider failover? |
|:------------|:-----------------|:-----------------|:----------------------------|
| *(pre-flight)* | Missing Inference Token | `AiException` / `HetznerApiException` | No (configuration error) |
| *(pre-flight)* | Invalid PDF, remote image URL (when disabled), or >32 MiB attachment | `UnsupportedAttachmentException` | **No** (keeps EU documents on-prem) |
| `400`, `404`, `422` | Malformed body, unsupported parameter, or chat/embedding model route mismatch | `AiException` (with model/route hint) | No |
| `401`, `403` | Invalid Bearer token or unauthorized model | `AiException` | No |
| `413` | Payload exceeds 32 MiB | `AiException` (status and original request exception preserved) | No |
| `429` (RPM) | Per-minute rate limit reached (`Retry-After` exposed as seconds, without automatic waiting) | `RateLimitedException` | **Yes** |
| `402` / `429` (EUR cap) | Monthly EUR consumption cap exhausted on this Inference Token | `InsufficientCreditsException` | **Yes** |
| `502`, `503`, `504`, `529` | Upstream overload or 300-second gateway timeout | `ProviderOverloadedException` | **Yes** |

`HetznerRateLimitedException` extends the SDK's `RateLimitedException` and exposes `retryAfter` (seconds or `null`), including HTTP-date headers. The SDK may immediately try the next provider; this driver does not sleep or retry automatically. DNS, connection, and client-timeout failures map to `ProviderOverloadedException` and can fail over too. HTTP status and the original cause remain in the exception chain. Authorization failures remain non-failoverable, even when their message contains words such as “insufficient” or “billing”.

Standalone Prism requests throw `HetznerRequestException`, a `PrismException` subclass carrying HTTP status, cause, `retryAfter`, and the consumption-cap classification. Client utilities throw `HetznerApiException` with the original cause.

### Multi-token EU failover pattern

Because both `RateLimitedException` and `InsufficientCreditsException` implement `FailoverableException`, you can chain two Hetzner connections (or a secondary EU provider) without ever leaving European jurisdiction:

```php
use function Laravel\Ai\agent;

$response = agent(instructions: 'Answer customer questions.')
    ->prompt($message, provider: ['hetzner-primary', 'hetzner-overflow']);
```
