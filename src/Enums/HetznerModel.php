<?php

namespace Mindtwo\LaravelAiHetzner\Enums;

enum HetznerModel: string
{
    case Glm53 = 'zai-org/GLM-5.3';
    case Glm53Flash = 'zai-org/GLM-5.3-Flash';
    case Kolibri1 = 'Aleph-Alpha/Kolibri-1';
    case BgeM3 = 'BAAI/bge-m3';

    /**
     * Get the human-readable model label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Glm53 => 'GLM 5.3',
            self::Glm53Flash => 'GLM 5.3 Flash',
            self::Kolibri1 => 'Kolibri 1',
            self::BgeM3 => 'BGE M3',
        };
    }

    /**
     * Get secondary identifiers returned by Hetzner's /v1/models endpoint or convenient short names.
     *
     * @return list<string>
     */
    public function aliases(): array
    {
        return match ($this) {
            self::Glm53 => ['z-ai/glm-5.3', 'glm-5.3', 'glm'],
            self::Glm53Flash => ['z-ai/glm-5.3-flash', 'glm-5.3-flash', 'glm-flash'],
            self::Kolibri1 => ['aleph-alpha/kolibri-1', 'kolibri-1', 'kolibri'],
            self::BgeM3 => ['baai/bge-m3', 'bge-m3'],
        };
    }

    /**
     * Get all recognized API identifiers for this model (primary + Hetzner secondary IDs).
     *
     * @return list<string>
     */
    public function apiIdentifiers(): array
    {
        return match ($this) {
            self::Glm53 => [self::Glm53->value, 'z-ai/glm-5.3'],
            self::Glm53Flash => [self::Glm53Flash->value, 'z-ai/glm-5.3-flash'],
            self::Kolibri1 => [self::Kolibri1->value],
            self::BgeM3 => [self::BgeM3->value, 'baai/bge-m3'],
        };
    }

    /**
     * Get the model's maximum context window in tokens.
     */
    public function contextWindow(): int
    {
        return match ($this) {
            self::Glm53, self::Glm53Flash => 1_048_576,
            self::Kolibri1 => 262_144,
            self::BgeM3 => 8_192,
        };
    }

    /**
     * Determine if the model is an embedding model.
     */
    public function isEmbedding(): bool
    {
        return $this === self::BgeM3;
    }

    /**
     * Determine if the model supports chat and text generation.
     */
    public function isChat(): bool
    {
        return ! $this->isEmbedding();
    }

    /**
     * Determine if the model supports native image / vision input.
     */
    public function supportsVision(): bool
    {
        return $this === self::Glm53Flash;
    }

    /**
     * Determine if the model supports reasoning effort controls (`none`, `low`, `medium`, `high`).
     */
    public function supportsReasoning(): bool
    {
        return $this->isChat();
    }

    /**
     * Determine if the model supports function / tool calling.
     */
    public function supportsTools(): bool
    {
        return $this->isChat();
    }

    /**
     * Determine if the model supports JSON Schema structured outputs.
     */
    public function supportsStructuredOutput(): bool
    {
        return $this->isChat();
    }

    /**
     * Get the native vector dimensions for embedding models.
     */
    public function dimensions(): ?int
    {
        return match ($this) {
            self::BgeM3 => 1024,
            default => null,
        };
    }

    /**
     * Determine if the embedding model supports Matryoshka dimension truncation via the `dimensions` parameter.
     */
    public function supportsCustomDimensions(): bool
    {
        return false;
    }

    /**
     * Resolve a configured alias and then canonicalize built-in identifiers.
     *
     * @param  array<string, string>  $aliases
     */
    public static function resolveIdentifier(self|string $model, array $aliases = []): string
    {
        if ($model instanceof self) {
            return $model->value;
        }

        $model = trim($model);

        foreach ($aliases as $alias => $target) {
            if (strcasecmp($alias, $model) === 0) {
                $model = trim($target);
                break;
            }
        }

        $resolved = self::resolve($model);

        return $resolved === null ? $model : $resolved->value;
    }

    /**
     * Resolve a HetznerModel case from a canonical ID, secondary Hetzner ID, or short alias.
     */
    public static function resolve(self|string $model): ?self
    {
        if ($model instanceof self) {
            return $model;
        }

        $normalized = strtolower(trim($model));

        foreach (self::cases() as $case) {
            if (strtolower($case->value) === $normalized) {
                return $case;
            }

            foreach ($case->aliases() as $alias) {
                if (strtolower($alias) === $normalized) {
                    return $case;
                }
            }
        }

        return null;
    }
}
