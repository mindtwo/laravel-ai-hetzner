<?php

namespace Mindtwo\LaravelAiHetzner;

use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Ai\Contracts\Gateway\EmbeddingGateway;
use Laravel\Ai\Contracts\Gateway\StepTextGateway;
use Laravel\Ai\Contracts\Providers\EmbeddingProvider;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Providers\Concerns;
use Laravel\Ai\Providers\Provider;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;

class HetznerProvider extends Provider implements EmbeddingProvider, TextProvider
{
    use Concerns\GeneratesEmbeddings;
    use Concerns\GeneratesText;
    use Concerns\HasEmbeddingGateway;
    use Concerns\HasTextGateway;
    use Concerns\StreamsText;

    public function __construct(
        protected HetznerGateway $hetznerGateway,
        protected array $config,
        protected Dispatcher $events,
    ) {}

    public function textGateway(): StepTextGateway
    {
        return $this->textGateway ?? $this->hetznerGateway;
    }

    public function embeddingGateway(): EmbeddingGateway
    {
        return $this->embeddingGateway ?? $this->hetznerGateway;
    }

    /**
     * Get the credentials for the Hetzner Inference API provider.
     *
     * @return array{key: string|null}
     */
    public function providerCredentials(): array
    {
        return [
            'key' => isset($this->config['key']) ? (string) $this->config['key'] : null,
        ];
    }

    /**
     * Get the name of the default text model.
     */
    public function defaultTextModel(): string
    {
        return $this->resolveModel(
            (string) (data_get($this->config, 'models.text.default') ?: HetznerModel::Glm53Flash->value)
        );
    }

    /**
     * Get the name of the cheapest text model.
     */
    public function cheapestTextModel(): string
    {
        return $this->resolveModel(
            (string) (data_get($this->config, 'models.text.cheapest') ?: HetznerModel::Kolibri1->value)
        );
    }

    /**
     * Get the name of the smartest text model.
     */
    public function smartestTextModel(): string
    {
        return $this->resolveModel(
            (string) (data_get($this->config, 'models.text.smartest') ?: HetznerModel::Glm53->value)
        );
    }

    /**
     * Get the name of the configured vision-capable text model.
     */
    public function visionTextModel(): string
    {
        return $this->resolveModel(
            (string) (data_get($this->config, 'models.text.vision') ?: HetznerModel::Glm53Flash->value)
        );
    }

    /**
     * Get the name of the default embeddings model.
     */
    public function defaultEmbeddingsModel(): string
    {
        return $this->resolveModel(
            (string) (data_get($this->config, 'models.embeddings.default') ?: HetznerModel::BgeM3->value)
        );
    }

    /**
     * Get the default dimensions of the default embeddings model.
     */
    public function defaultEmbeddingsDimensions(): int
    {
        return (int) (data_get($this->config, 'models.embeddings.dimensions') ?: 1024);
    }

    /**
     * Get the default request timeout in seconds for this connection.
     */
    public function defaultTimeout(): int
    {
        return max(1, (int) ($this->config['timeout'] ?? 120));
    }

    /**
     * Resolve a model identifier through custom config aliases and known Hetzner model IDs.
     */
    public function resolveModel(HetznerModel|string $model): string
    {
        if ($model instanceof HetznerModel) {
            return $model->value;
        }

        $trimmed = trim($model);
        $aliases = (array) data_get($this->config, 'models.aliases', []);

        foreach ($aliases as $alias => $target) {
            if (is_string($alias) && is_string($target) && strtolower($alias) === strtolower($trimmed)) {
                return $target;
            }
        }

        $resolved = HetznerModel::resolve($trimmed);

        return $resolved !== null ? $resolved->value : $trimmed;
    }

    /**
     * Determine whether the `dimensions` parameter should be sent to `/v1/embeddings`.
     */
    public function shouldSendEmbeddingsDimensions(string $resolvedModel, int $dimensions): bool
    {
        $configured = data_get($this->config, 'models.embeddings.send_dimensions');

        if ($configured !== null && $configured !== '') {
            return filter_var($configured, FILTER_VALIDATE_BOOL);
        }

        $known = HetznerModel::resolve($resolvedModel);

        if ($known !== null) {
            return $known->supportsCustomDimensions();
        }

        return $dimensions !== $this->defaultEmbeddingsDimensions();
    }

    /**
     * Get the configured embeddings encoding format ("float" or "base64"), if any.
     */
    public function embeddingsEncodingFormat(): ?string
    {
        $format = data_get($this->config, 'models.embeddings.encoding_format');

        return is_string($format) && $format !== '' ? $format : null;
    }
}
