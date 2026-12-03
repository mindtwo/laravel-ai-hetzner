# Configuration and Models

`mindtwo/laravel-ai-hetzner` registers a default `hetzner` connection in `ai.providers.hetzner` from [`config/ai-hetzner.php`](../config/ai-hetzner.php) unless your application already defines `ai.providers.hetzner` in `config/ai.php`.

## Environment variables

Only an Inference Token from the Hetzner Console is required to start sending requests. Both `HETZNER_AI_API_KEY` and `HETZNER_INFERENCE_TOKEN` are supported so Laravel apps can share environment configurations with `hcloud` or Python tooling.

| Variable | Default | Description |
|:---------|:--------|:------------|
| `HETZNER_AI_API_KEY` | `HETZNER_INFERENCE_TOKEN` | Bearer token created under **Inference** in the Hetzner Console |
| `HETZNER_INFERENCE_TOKEN` | `null` | Fallback variable read when `HETZNER_AI_API_KEY` is unset |
| `HETZNER_AI_URL` | `https://inference.hetzner.com/v1` | Base URL of the Hetzner Inference API (including `/v1`) |
| `HETZNER_AI_API` | `chat` | Default wire protocol: `chat`, `responses`, or `messages` |
| `HETZNER_AI_ANTHROPIC_VERSION` | `2023-06-01` | `anthropic-version` header sent on `/v1/messages` and `/v1/messages/count_tokens` |
| `HETZNER_AI_TIMEOUT` | `120` | Timeout for client utilities and standalone Prism. SDK agents and embeddings keep their explicit SDK timeouts; see below. |
| `HETZNER_AI_MODEL` | `zai-org/GLM-5.3-Flash` | Default text generation model (`models.text.default`) |
| `HETZNER_AI_CHEAPEST_MODEL` | `Aleph-Alpha/Kolibri-1` | Cheapest text tier (`models.text.cheapest`) |
| `HETZNER_AI_SMARTEST_MODEL` | `zai-org/GLM-5.3` | Smartest text tier (`models.text.smartest`) |
| `HETZNER_AI_VISION_MODEL` | `zai-org/GLM-5.3-Flash` | Manual vision model helper (`models.text.vision`); select it explicitly when prompting |
| `HETZNER_AI_EMBEDDINGS_MODEL` | `BAAI/bge-m3` | Default embedding model (`models.embeddings.default`) |
| `HETZNER_AI_EMBEDDINGS_DIMENSIONS` | `1024` | Expected vector dimensions for the default embedding model |
| `HETZNER_AI_EMBEDDINGS_SEND_DIMENSIONS` | `null` (auto) | Boolean override controlling whether `dimensions` is sent to `/v1/embeddings` |
| `HETZNER_AI_EMBEDDINGS_ENCODING_FORMAT` | `null` | Optional `/v1/embeddings` encoding format (`float` or `base64`) |
| `HETZNER_AI_REASONING_EFFORT` | `null` | Global reasoning effort default (`none`, `low`, `medium`, or `high`) |
| `HETZNER_AI_SEED` | `null` | Global deterministic sampling seed |
| `HETZNER_AI_INLINE_REMOTE_IMAGES` | `true` | Download and base64-encode external `Image::fromUrl()` attachments before sending |
| `HETZNER_AI_PDF_MODE` | `text` | Default PDF conversion strategy: `text`, `images`, or `both` |
| `HETZNER_AI_PDF_RENDERER` | `auto` | PDF rasterizer: `auto`, `pdftoppm`, or `imagick` |
| `HETZNER_AI_PDFTOPPM_PATH` | `pdftoppm` | Binary path when `pdftoppm` is not on the system `PATH` |
| `HETZNER_AI_PDF_MAX_PAGES` | `20` | Maximum rendered pages allowed per PDF in `images` and `both` modes |
| `HETZNER_AI_PDF_DPI` | `144` | Rasterization resolution in DPI for PDF page images |
| `HETZNER_AI_MAX_REQUEST_BYTES` | `33554432` (32 MiB) | Pre-flight payload ceiling matching Hetzner's HTTP 413 limit |

## Timeouts and vision selection

`HETZNER_AI_TIMEOUT` defaults to 120 seconds for the `Hetzner` client utilities and standalone Prism calls. The SDK resolves agent timeouts before calling this driver: its default is 60 seconds, and embeddings default to 30 seconds. Set `prompt(..., timeout: 120)`, `stream(..., timeout: 120)`, an agent `timeout()` / `#[Timeout(120)]`, or `generate(..., timeout: 120)` for longer SDK requests. The driver preserves explicit values, including an explicit 60-second timeout.

`HETZNER_AI_VISION_MODEL` backs `HetznerProvider::visionTextModel()`. It does not automatically replace the selected model when attachments arrive. Pass the helper's result as `model:` when sending images or rendered PDF pages; explicit model and cheapest/smartest choices remain in effect.

A host-only base URL automatically gains `/v1`. A URL with a path, such as `https://proxy.example.org/custom/api`, is treated as the exact API root for prompts, embeddings, model discovery, and token counting.

Secondary `driver: hetzner` connections inherit package model, option, header, timeout, and attachment defaults. Each connection must supply its own token; credentials are never inherited from the default connection.

## EU open-weight model catalog

All models on the Hetzner Inference API run in GDPR-compliant European data centers with strict zero data retention (no prompt logging and no model training on customer data).

The `Mindtwo\LaravelAiHetzner\Enums\HetznerModel` backed enum provides typed access to the official catalog, secondary `/v1/models` identifiers, context lengths, and capability flags:

| Enum case | Primary Hugging Face ID | Secondary `/v1/models` ID | Context window | Architecture | Capabilities |
|:----------|:------------------------|:--------------------------|:---------------|:-------------|:-------------|
| `HetznerModel::Glm53Flash` | `zai-org/GLM-5.3-Flash` | `z-ai/glm-5.3-flash` | 1,048,576 tokens | 320B MoE (NVFP4), MIT | Chat, Code, **Vision**, Reasoning, Tools, JSON Schema, Seed |
| `HetznerModel::Glm53` | `zai-org/GLM-5.3` | `z-ai/glm-5.3` | 1,048,576 tokens | 753B MoE (NVFP4) | Flagship Agentic Coding, Reasoning, Tools, JSON Schema, Seed |
| `HetznerModel::Kolibri1` | `Aleph-Alpha/Kolibri-1` | – | 262,144 tokens | 78B / 3.5B active MoE (NVFP4), Apache 2.0 | German/English Chat & Code, Reasoning, Tools, JSON Schema, Seed |
| `HetznerModel::BgeM3` | `BAAI/bge-m3` | `baai/bge-m3` | 8,192 tokens | 0.57B Dense (BF16) | Multilingual Embeddings (>100 languages, 1,024 dimensions) |

## Model tiers

Laravel AI SDK model selection attributes resolve directly to the configured tiers on `HetznerProvider`:

```php
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Attributes\UseCheapestModel;
use Laravel\Ai\Attributes\UseSmartestModel;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

#[Provider('hetzner')]
#[UseCheapestModel] // Resolves to Aleph-Alpha/Kolibri-1
class GermanTicketClassifier implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'Ordne eingehende Kundenanfragen einer Kategorie zu.';
    }
}

#[Provider('hetzner')]
#[UseSmartestModel] // Resolves to zai-org/GLM-5.3
class SecurityAuditAgent implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'Inspect the diff for authorization and SQL injection flaws.';
    }
}
```

## Short aliases and future catalog models

Built-in aliases let you reference models concisely in `#[Model('...')]`, `agent()->prompt(..., model: '...')`, `Embeddings::for(...)->generate(..., model: '...')`, and `Hetzner::countTokens(..., model: '...')`:

| Short alias | Resolved canonical model ID |
|:------------|:----------------------------|
| `glm`, `glm-5.3` | `zai-org/GLM-5.3` |
| `glm-flash`, `glm-5.3-flash` | `zai-org/GLM-5.3-Flash` |
| `kolibri`, `kolibri-1` | `Aleph-Alpha/Kolibri-1` |
| `bge-m3` | `BAAI/bge-m3` |

When Hetzner adds new open-weight models to `/v1/models`, pass their Hugging Face ID directly or register project-specific aliases and context windows in `config/ai-hetzner.php` without waiting for a package update:

```php
// config/ai-hetzner.php
'models' => [
    'text' => [
        'default' => env('HETZNER_AI_MODEL', 'zai-org/GLM-5.3-Flash'),
        'cheapest' => env('HETZNER_AI_CHEAPEST_MODEL', 'Aleph-Alpha/Kolibri-1'),
        'smartest' => env('HETZNER_AI_SMARTEST_MODEL', 'zai-org/GLM-5.3'),
        'vision' => env('HETZNER_AI_VISION_MODEL', 'zai-org/GLM-5.3-Flash'),
    ],
    'aliases' => [
        'de-fast' => 'Aleph-Alpha/Kolibri-1',
        'next-gen' => 'Qwen/Qwen3-235B-A22B',
    ],
    'context_windows' => [
        'Qwen/Qwen3-235B-A22B' => 262_144,
    ],
],
```

## Multiple connections and monthly consumption caps

Hetzner Inference Tokens support per-token monthly EUR consumption caps in the Hetzner Console (up to 20 tokens per account by default). Every entry in `config/ai.php` with `'driver' => 'hetzner'` resolves through this package, allowing separate tokens per workload or tenant:

```php
// config/ai.php
'providers' => [
    'hetzner-support' => [
        'driver' => 'hetzner',
        'key' => env('HETZNER_SUPPORT_TOKEN'),
        'models' => [
            'text' => ['default' => 'Aleph-Alpha/Kolibri-1'],
        ],
    ],
    'hetzner-engineering' => [
        'driver' => 'hetzner',
        'key' => env('HETZNER_ENGINEERING_TOKEN'),
        'api' => 'responses',
        'options' => [
            'reasoning_effort' => 'high',
        ],
        'models' => [
            'text' => ['default' => 'zai-org/GLM-5.3'],
        ],
    ],
],
```
