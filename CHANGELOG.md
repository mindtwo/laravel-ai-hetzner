# Changelog

All notable changes to `mindtwo/laravel-ai-hetzner` will be documented in this file.

## 2.0.0 - 2026-12-03

### Breaking changes

- Require Laravel AI SDK ^1.4 instead of ^0.3 and replace its removed Prism bridge with a package-owned single-step adapter.
- Delegate tool execution and approvals to the SDK and use its input/output token usage objects. Read `usage->inputTokens` / `usage->outputTokens` instead of `promptTokens` / `completionTokens`, and `EmbeddingsResponse::usage->inputTokens` instead of `tokens`.
- Preserve SDK agent and embedding timeouts. `HETZNER_AI_TIMEOUT` configures client utilities and standalone Prism requests; set SDK timeouts explicitly with `timeout:` or `#[Timeout]`.
- Expose standalone Prism HTTP failures as `HetznerRequestException`, a `PrismException` subclass preserving status, cause, consumption-cap classification, and retry metadata.

### Fixes

- Fix remote attachment downloads, data-URL conversion, MIME normalization, image-ID rejection, payload checks, and PDF renderer cleanup.
- Preserve generation options across protocols, normalize reasoning overrides, keep Messages tools with structured output, and align usage totals.
- Preserve HTTP error causes and retry metadata, distinguish financial caps from RPM limits, and support connection-error failover.
- Align connection inheritance, base URLs, context-window overrides, and status diagnostics; correct timeout and vision-helper documentation.

## 1.0.0 - 2026-12-03

- Initial release of the `hetzner` driver for the Laravel AI SDK (`laravel/ai` ^0.3, `prism-php/prism` ^0.99.22).
- Full support for Hetzner Inference API models (`zai-org/GLM-5.3`, `zai-org/GLM-5.3-Flash`, `Aleph-Alpha/Kolibri-1`, `BAAI/bge-m3`), model tiers, short aliases, and custom future models.
- Full support for all three wire protocols: OpenAI Chat Completions (`/v1/chat/completions`), OpenAI Responses (`/v1/responses`), and Anthropic Messages (`/v1/messages` with `Authorization: Bearer`).
- Added fluent `HetznerOptions` builder with cross-protocol reasoning normalization, deterministic `seed`, `stop`, `logprobs`, and attachment overrides.
- Added prompt caching (`cached_tokens`) and reasoning token telemetry across synchronous and streaming responses.
- Added automatic base64 inlining for remote image URLs, text/PDF document conversion (`text`, `images`, `both`), and pre-flight 32 MiB payload enforcement.
- Added `Hetzner` facade (`health`, `models`, `hasModel`, `contextWindow`, `countTokens`, `fits`) and `hetzner:status` Artisan command.
