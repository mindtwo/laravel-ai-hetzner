<?php

use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;

$setting = static fn (string $key, mixed $default = null): mixed => filled(env($key)) ? env($key) : $default;

return [

    /*
    |--------------------------------------------------------------------------
    | Hetzner AI Driver
    |--------------------------------------------------------------------------
    |
    | This configuration is registered automatically as the "hetzner" provider
    | on the Laravel AI SDK unless your application already defines an entry
    | at "ai.providers.hetzner". You may add additional connections in your
    | "config/ai.php" file using 'driver' => 'hetzner' (for example, to
    | isolate monthly consumption caps per Hetzner Inference Token).
    |
    */

    'driver' => 'hetzner',

    /*
    |--------------------------------------------------------------------------
    | Inference API Base URL & Token
    |--------------------------------------------------------------------------
    |
    | Hetzner hosts all open-weight models in European data centers with strict
    | zero data retention. Create an Inference Token in your Hetzner Console
    | under the "Inference" section and assign a monthly consumption cap.
    |
    */

    'url' => $setting('HETZNER_AI_URL', 'https://inference.hetzner.com/v1'),

    'key' => $setting('HETZNER_AI_API_KEY', $setting('HETZNER_INFERENCE_TOKEN')),

    /*
    |--------------------------------------------------------------------------
    | Wire Protocol (API Compatibility Mode)
    |--------------------------------------------------------------------------
    |
    | Hetzner's Inference API speaks three wire protocols out of the box:
    | - "chat":      OpenAI Chat Completions (POST /v1/chat/completions)
    | - "responses": OpenAI Responses API    (POST /v1/responses)
    | - "messages":  Anthropic Messages API  (POST /v1/messages via Bearer auth)
    |
    | You may also override this per agent via HetznerOptions::make()->api(...).
    |
    */

    'api' => $setting('HETZNER_AI_API', 'chat'),

    'anthropic_version' => $setting('HETZNER_AI_ANTHROPIC_VERSION', '2023-06-01'),

    /*
    |--------------------------------------------------------------------------
    | Default Request Timeout
    |--------------------------------------------------------------------------
    |
    | Hetzner's Inference API enforces a server-side ceiling of 300 seconds per
    | request. Deep reasoning runs on large context windows benefit from a
    | higher timeout. This sets the client utilities / standalone Prism default;
    | SDK agents use their explicit timeout, timeout() or #[Timeout] (default 60 s),
    | and SDK embeddings use generate(timeout: ...) (default 30 s).
    |
    */

    'timeout' => (int) $setting('HETZNER_AI_TIMEOUT', 120),

    /*
    |--------------------------------------------------------------------------
    | Custom HTTP Headers
    |--------------------------------------------------------------------------
    |
    | Extra headers attached to every outgoing request. Null or empty values
    | are automatically stripped before sending.
    |
    */

    'headers' => [
        //
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Generation Options
    |--------------------------------------------------------------------------
    |
    | Default sampling, reproducibility, and reasoning parameters merged under
    | any per-agent providerOptions(). Reasoning effort ("none", "low",
    | "medium", "high") is automatically mapped to "reasoning_effort" on chat/completions
    | and "reasoning.effort" on responses.
    |
    */

    'options' => array_filter([
        'reasoning_effort' => $setting('HETZNER_AI_REASONING_EFFORT'),
        'seed' => filled($setting('HETZNER_AI_SEED')) ? (int) $setting('HETZNER_AI_SEED') : null,
    ], static fn (mixed $value): bool => $value !== null && $value !== ''),

    /*
    |--------------------------------------------------------------------------
    | Media & Document Attachments
    |--------------------------------------------------------------------------
    |
    | 1. Remote Images: Hetzner does not fetch external image_url links; images
    |    must be transmitted inline as base64 data URLs. When enabled, remote
    |    Image::fromUrl() attachments are downloaded and base64-encoded for you.
    | 2. Documents: Text files are inlined as <document> blocks, and PDFs are
    |    converted via "text", "images", or "both" modes.
    | 3. Payload Guard: Hetzner rejects payloads above 32 MiB with HTTP 413.
    |
    */

    'attachments' => [
        'inline_remote_images' => (bool) $setting('HETZNER_AI_INLINE_REMOTE_IMAGES', true),
        'pdf' => $setting('HETZNER_AI_PDF_MODE', 'text'),
        'renderer' => $setting('HETZNER_AI_PDF_RENDERER', 'auto'),
        'pdftoppm' => $setting('HETZNER_AI_PDFTOPPM_PATH', 'pdftoppm'),
        'max_pages' => (int) $setting('HETZNER_AI_PDF_MAX_PAGES', 20),
        'dpi' => (int) $setting('HETZNER_AI_PDF_DPI', 144),
        'max_request_bytes' => (int) $setting('HETZNER_AI_MAX_REQUEST_BYTES', 32 * 1024 * 1024),
    ],

    /*
    |--------------------------------------------------------------------------
    | Model Tiers, Embeddings & Aliases
    |--------------------------------------------------------------------------
    |
    | Sensible defaults mapped to Hetzner's EU-hosted open-weight catalog so
    | #[UseCheapestModel], #[UseSmartestModel] and embeddings work
    | out of the box. The vision entry is a manual model-selection helper,
    | while remaining completely customizable via .env or
    | custom aliases for new models added to the Hetzner catalog.
    |
    */

    'models' => [
        'text' => [
            'default' => $setting('HETZNER_AI_MODEL', HetznerModel::Glm53Flash->value),
            'cheapest' => $setting('HETZNER_AI_CHEAPEST_MODEL', HetznerModel::Kolibri1->value),
            'smartest' => $setting('HETZNER_AI_SMARTEST_MODEL', HetznerModel::Glm53->value),
            'vision' => $setting('HETZNER_AI_VISION_MODEL', HetznerModel::Glm53Flash->value),
        ],

        'embeddings' => [
            'default' => $setting('HETZNER_AI_EMBEDDINGS_MODEL', HetznerModel::BgeM3->value),
            'dimensions' => (int) $setting('HETZNER_AI_EMBEDDINGS_DIMENSIONS', 1024),
            'send_dimensions' => $setting('HETZNER_AI_EMBEDDINGS_SEND_DIMENSIONS'),
            'encoding_format' => $setting('HETZNER_AI_EMBEDDINGS_ENCODING_FORMAT'),
        ],

        // Optional additions and overrides; built-in metadata lives on HetznerModel.
        'aliases' => [],
        'context_windows' => [],
    ],

];
