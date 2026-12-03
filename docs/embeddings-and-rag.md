# Embeddings and RAG

Hetzner hosts **`BAAI/bge-m3`** (`HetznerModel::BgeM3`) in European data centers via `POST /v1/embeddings`—a dense multilingual embedding model supporting more than 100 languages (including strong German and English retrieval performance), an **8,192-token** context window, and **1,024-dimensional** vectors.

## Generating embeddings

```php
use Laravel\Ai\Embeddings;

$response = Embeddings::for([
    'Auftragsverarbeitung gemaess Art. 28 DSGVO in europaeischen Rechenzentren.',
    'Zero data retention policy for enterprise AI workloads.',
])->generate(provider: 'hetzner');

$vectors = $response->embeddings; // list<list<float>> (each 1024 floats)
$tokens  = $response->usage->inputTokens;     // Total input tokens billed
```

Short aliases (`bge-m3`) and Hetzner's secondary catalog ID (`baai/bge-m3`) resolve to `BAAI/bge-m3` automatically.

## How `dimensions` is handled on `/v1/embeddings`

Laravel's AI SDK always passes an integer `$dimensions` value (defaulting to `defaultEmbeddingsDimensions()`, `1024`) into the provider gateway. However, Hetzner's `/v1/embeddings` endpoint rejects the `dimensions` request field for models that do not implement Matryoshka dimension truncation:

> `The request to /v1/embeddings contains dimensions for a model that does not support it. Remove dimensions from the request.`

`HetznerGateway` prevents this error automatically:

1. **For `BAAI/bge-m3` (`1024` dimensions)**: `dimensions` is omitted from the outgoing JSON payload so `/v1/embeddings` succeeds out of the box.
2. **Pre-flight dimension validation**: Calling `->dimensions(512)` against `BAAI/bge-m3` throws an `InvalidArgumentException` immediately before making a network call, explaining that `BAAI/bge-m3` outputs fixed 1,024-dimensional vectors.
3. **Custom / Matryoshka models**: When you pass a custom embedding model ID with non-default dimensions (or set `HETZNER_AI_EMBEDDINGS_SEND_DIMENSIONS=true`), `HetznerGateway` forwards `'dimensions' => $dimensions` in the request body.

## Encoding format (`float` vs. `base64`)

Hetzner supports both `float` and `base64` vector encoding formats on `/v1/embeddings`. Configure `HETZNER_AI_EMBEDDINGS_ENCODING_FORMAT` in `.env` or per connection in `config/ai-hetzner.php`:

```php
'models' => [
    'embeddings' => [
        'default' => env('HETZNER_AI_EMBEDDINGS_MODEL', 'BAAI/bge-m3'),
        'dimensions' => (int) env('HETZNER_AI_EMBEDDINGS_DIMENSIONS', 1024),
        'send_dimensions' => env('HETZNER_AI_EMBEDDINGS_SEND_DIMENSIONS'),
        'encoding_format' => env('HETZNER_AI_EMBEDDINGS_ENCODING_FORMAT', 'float'),
    ],
],
```

## Retrieval-Augmented Generation (RAG) with PostgreSQL `pgvector`

Combine `BAAI/bge-m3` embeddings with `Aleph-Alpha/Kolibri-1` or `zai-org/GLM-5.3-Flash` for a 100% EU-hosted RAG pipeline:

```php
use App\Models\KnowledgeChunk;
use Laravel\Ai\Embeddings;

use function Laravel\Ai\agent;

// 1. Embed the user query in Europe with BAAI/bge-m3 (1024 dimensions):
$queryVector = Embeddings::for([$question])
    ->generate(provider: 'hetzner')
    ->embeddings[0];

// 2. Retrieve nearest chunks (e.g. pgvector cosine distance):
$context = KnowledgeChunk::query()
    ->whereVectorSimilarTo('embedding', $queryVector, minSimilarity: 0.72)
    ->limit(5)
    ->pluck('content')
    ->implode("\n\n---\n\n");

// 3. Answer grounded strictly in the retrieved context:
$answer = agent(
    instructions: "Answer using only the provided context:\n\n{$context}",
)->prompt($question, provider: 'hetzner', model: 'kolibri')->text;
```
