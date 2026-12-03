# Laravel AI Hetzner Documentation

Reference documentation for `mindtwo/laravel-ai-hetzner`, the `hetzner` provider driver for the [Laravel AI SDK](https://laravel.com/docs/ai-sdk) targeting the [Hetzner Inference API](https://docs.hetzner.com/ai/inference-api/overview/).

## Guides

| Guide | Topics covered |
|:------|:---------------|
| [Configuration and Models](configuration-and-models.md) | Environment variables, `config/ai-hetzner.php`, EU model catalog (`GLM 5.3`, `GLM 5.3 Flash`, `Kolibri 1`, `BGE M3`), model tiers, short aliases, custom future models, and multi-token connections |
| [Wire Protocols and Options](wire-protocols-and-options.md) | Switching between `chat` (`/v1/chat/completions`), `responses` (`/v1/responses`), and `messages` (`/v1/messages`), fluent `HetznerOptions` builder, reasoning normalization, prompt caching, streaming, tools, and JSON Schema structured output |
| [Attachments and Vision](attachments-and-vision.md) | Multimodal vision with `GLM 5.3 Flash`, automatic base64 inlining for remote image URLs, text document wrapping, PDF modes (`text`, `images`, `both`), renderer setup (`pdftoppm` and Imagick), and 32 MiB payload limits |
| [Embeddings and RAG](embeddings-and-rag.md) | Multilingual 1024-dimensional embeddings with `BAAI/bge-m3`, fixed vs. Matryoshka dimension handling, `encoding_format`, and vector search integration |
| [Client, Failover, and Operations](client-failover-and-operations.md) | `Hetzner` facade (`health`, `models`, `hasModel`, `contextWindow`, `countTokens`, `fits`), `hetzner:status` CLI check, HTTP error mapping (`429` RPM vs. monthly EUR consumption cap, `504` gateway timeout), and provider failover |

## Quick navigation by task

- **Set up an Inference Token and model defaults** -> [Configuration and Models](configuration-and-models.md#environment-variables)
- **Use `#[UseCheapestModel]` (`Kolibri 1`) or `#[UseSmartestModel]` (`GLM 5.3`)** -> [Configuration and Models](configuration-and-models.md#model-tiers)
- **Control `reasoning_effort`, extended `thinking`, or `seed` per agent** -> [Wire Protocols and Options](wire-protocols-and-options.md#fluent-hetzneroptions-builder)
- **Use Anthropic `/v1/messages` or OpenAI `/v1/responses` on Hetzner** -> [Wire Protocols and Options](wire-protocols-and-options.md#choosing-a-wire-protocol)
- **Attach PDFs, scans, Markdown files, or remote images** -> [Attachments and Vision](attachments-and-vision.md)
- **Generate `BAAI/bge-m3` embeddings without `400` dimension errors** -> [Embeddings and RAG](embeddings-and-rag.md)
- **Count input tokens before sending or isolate monthly EUR budgets** -> [Client, Failover, and Operations](client-failover-and-operations.md)
