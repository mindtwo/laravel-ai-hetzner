<?php

namespace Mindtwo\LaravelAiHetzner\Client;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;

/**
 * Metadata for a model returned by Hetzner's `GET /v1/models` endpoint, enriched with catalog details.
 *
 * @implements Arrayable<string, mixed>
 */
final readonly class ModelInfo implements Arrayable, JsonSerializable
{
    public function __construct(
        public string $id,
        public string $canonicalId,
        public ?string $ownedBy = null,
        public ?int $created = null,
        public ?int $contextWindow = null,
        public bool $supportsVision = false,
        public bool $supportsReasoning = false,
        public bool $isEmbedding = false,
        public ?HetznerModel $catalogModel = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, int>  $configuredContextWindows
     */
    public static function fromApiPayload(array $payload, array $configuredContextWindows = []): self
    {
        $id = (string) ($payload['id'] ?? '');
        $catalog = HetznerModel::resolve($id);
        $canonicalId = $catalog !== null ? $catalog->value : $id;

        $contextWindow = isset($payload['max_model_len'])
            ? (int) $payload['max_model_len']
            : ($configuredContextWindows[$canonicalId] ?? $configuredContextWindows[$id] ?? $catalog?->contextWindow());

        return new self(
            id: $id,
            canonicalId: $canonicalId,
            ownedBy: isset($payload['owned_by']) ? (string) $payload['owned_by'] : null,
            created: isset($payload['created']) ? (int) $payload['created'] : null,
            contextWindow: $contextWindow !== null ? (int) $contextWindow : null,
            supportsVision: $catalog?->supportsVision() ?? false,
            supportsReasoning: $catalog?->supportsReasoning() ?? false,
            isEmbedding: $catalog?->isEmbedding() ?? false,
            catalogModel: $catalog,
        );
    }

    /**
     * Determine whether this served model matches a target model ID or alias.
     */
    public function matches(HetznerModel|string $target): bool
    {
        if ($target instanceof HetznerModel) {
            return $this->catalogModel === $target
                || in_array(strtolower($this->id), array_map('strtolower', $target->apiIdentifiers()), true);
        }

        if (strtolower($this->id) === strtolower($target) || strtolower($this->canonicalId) === strtolower($target)) {
            return true;
        }

        $resolvedTarget = HetznerModel::resolve($target);

        return $resolvedTarget !== null && $this->catalogModel === $resolvedTarget;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'canonical_id' => $this->canonicalId,
            'owned_by' => $this->ownedBy,
            'created' => $this->created,
            'context_window' => $this->contextWindow,
            'supports_vision' => $this->supportsVision,
            'supports_reasoning' => $this->supportsReasoning,
            'is_embedding' => $this->isEmbedding,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
