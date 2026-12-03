<?php

namespace Mindtwo\LaravelAiHetzner\Client;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Mindtwo\LaravelAiHetzner\Concerns\FailsOnRedirect;
use Mindtwo\LaravelAiHetzner\Enums\ApiMode;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;
use Mindtwo\LaravelAiHetzner\Exceptions\HetznerApiException;
use Prism\Prism\Exceptions\PrismException;
use Throwable;

class HetznerClient
{
    use FailsOnRedirect;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        public readonly string $connection,
        protected array $config,
    ) {}

    /**
     * Check whether the Hetzner Inference API is reachable and accepts the configured token. Never throws.
     */
    public function health(): bool
    {
        if (trim((string) ($this->config['key'] ?? '')) === '') {
            return false;
        }

        try {
            return $this->client(timeout: 10)->get($this->endpointUrl('models'))->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Retrieve the live model catalog enabled for this Inference Token (`GET /v1/models`).
     *
     * @return Collection<int, ModelInfo>
     */
    public function models(): Collection
    {
        $rawModels = $this->get('models')->json('data');
        $contextWindows = (array) data_get($this->config, 'models.context_windows', []);

        return (new Collection(is_array($rawModels) ? $rawModels : []))
            ->filter(static fn (mixed $item): bool => is_array($item) && isset($item['id']))
            ->map(static fn (array $item): ModelInfo => ModelInfo::fromApiPayload($item, $contextWindows))
            ->values();
    }

    /**
     * Retrieve the live model catalog deduplicated by canonical Hugging Face ID
     * (Hetzner's `/v1/models` lists both primary IDs and lowercase secondary aliases).
     *
     * @return Collection<int, ModelInfo>
     */
    public function uniqueModels(): Collection
    {
        return $this->models()
            ->sortByDesc(static fn (ModelInfo $info): int => $info->id === $info->canonicalId ? 1 : 0)
            ->unique(static fn (ModelInfo $info): string => strtolower($info->canonicalId))
            ->sortBy(static fn (ModelInfo $info): string => strtolower($info->canonicalId))
            ->values();
    }

    /**
     * Determine whether a model (matching both Hugging Face IDs and secondary Hetzner IDs) is served.
     */
    public function hasModel(HetznerModel|string $model): bool
    {
        $resolved = $this->resolveModel($model);

        return $this->models()->contains(
            static fn (ModelInfo $info): bool => $info->matches($resolved) || $info->matches($model)
        );
    }

    /**
     * Get the configured default text model for this connection.
     */
    public function model(): string
    {
        return $this->resolveModel(
            (string) (data_get($this->config, 'models.text.default') ?: HetznerModel::Glm53Flash->value)
        );
    }

    /**
     * Get the configured API wire protocol for this connection.
     */
    public function apiMode(): ApiMode
    {
        return ApiMode::parse(data_get($this->config, 'api'));
    }

    /**
     * Resolve the context window (in tokens) for a model, verifying availability when unknown locally.
     */
    public function contextWindow(HetznerModel|string|null $model = null): int
    {
        $resolved = $this->resolveModel($model ?? $this->model());

        $configured = data_get($this->config, 'models.context_windows.'.$resolved);
        if (is_numeric($configured)) {
            return (int) $configured;
        }

        $catalog = HetznerModel::resolve($resolved);
        if ($catalog !== null) {
            return $catalog->contextWindow();
        }

        $models = $this->models();
        $match = $models->first(static fn (ModelInfo $info): bool => $info->matches($resolved));

        if ($match !== null && $match->contextWindow !== null) {
            return $match->contextWindow;
        }

        throw HetznerApiException::modelNotAvailable(
            $this->connection,
            $resolved,
            array_values($models->map(static fn (ModelInfo $info): string => $info->id)->all()),
        );
    }

    /**
     * Count input tokens server-side using Hetzner's `POST /v1/messages/count_tokens` endpoint.
     *
     * @param  string|list<array{role: string, content: mixed}>  $input
     * @param  array<string, mixed>  $options
     */
    public function countTokens(
        string|array $input,
        ?string $instructions = null,
        HetznerModel|string|null $model = null,
        array $options = [],
    ): TokenCount {
        $resolvedModel = $this->resolveModel($model ?? $this->model());

        $messages = is_string($input)
            ? [['role' => 'user', 'content' => $input]]
            : $input;

        $payload = array_filter([
            'model' => $resolvedModel,
            'system' => $instructions,
            'messages' => $messages,
            ...$options,
        ], static fn (mixed $value): bool => $value !== null);

        $response = $this->post('messages/count_tokens', $payload, [
            'anthropic-version' => (string) ($this->config['anthropic_version'] ?? '2023-06-01'),
        ]);

        return new TokenCount(
            inputTokens: (int) ($response->json('input_tokens') ?? 0),
            contextWindow: $this->resolveContextWindowWithoutFailing($resolvedModel),
            model: $resolvedModel,
        );
    }

    /**
     * Determine whether `$input` plus `$reserve` output tokens fit inside the model's context window.
     *
     * @param  string|list<array{role: string, content: mixed}>  $input
     * @param  array<string, mixed>  $options
     */
    public function fits(
        string|array $input,
        int $reserve = 0,
        ?string $instructions = null,
        HetznerModel|string|null $model = null,
        array $options = [],
    ): bool {
        return $this->countTokens($input, $instructions, $model, $options)->fits($reserve);
    }

    /**
     * Resolve a model alias or enum to its canonical Hugging Face identifier.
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

    protected function resolveContextWindowWithoutFailing(string $resolvedModel): int
    {
        $configured = data_get($this->config, 'models.context_windows.'.$resolvedModel);

        if (is_numeric($configured)) {
            return (int) $configured;
        }

        return HetznerModel::resolve($resolvedModel)?->contextWindow() ?? 262_144;
    }

    protected function get(string $endpoint): Response
    {
        return $this->send('get', $endpoint);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $extraHeaders
     */
    protected function post(string $endpoint, array $payload, array $extraHeaders = []): Response
    {
        return $this->send('post', $endpoint, $payload, $extraHeaders);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $extraHeaders
     */
    protected function send(string $method, string $endpoint, array $payload = [], array $extraHeaders = []): Response
    {
        $key = trim((string) ($this->config['key'] ?? ''));

        if ($key === '') {
            throw HetznerApiException::missingToken($this->connection);
        }

        $url = $this->endpointUrl($endpoint);

        try {
            $request = $this->client()->withHeaders($extraHeaders);

            /** @var Response $response */
            $response = $method === 'get'
                ? $request->get($url)
                : $request->{$method}($url, $payload);

            return $response->throw();
        } catch (RequestException $e) {
            $json = $e->response->json();
            $message = is_array($json)
                ? (data_get($json, 'error.message') ?? data_get($json, 'message'))
                : null;

            if (! is_string($message) || trim($message) === '') {
                $message = trim($e->response->body()) ?: $e->response->reason();
            }

            throw HetznerApiException::requestFailed(
                $this->connection,
                '/v1/'.ltrim($endpoint, '/'),
                $e->response->status(),
                $message,
                $e,
            );
        } catch (ConnectionException|PrismException $e) {
            throw HetznerApiException::unreachable($this->connection, '/v1/'.ltrim($endpoint, '/'), $e);
        }
    }

    protected function client(?int $timeout = null): PendingRequest
    {
        $key = trim((string) ($this->config['key'] ?? ''));

        return Http::acceptJson()
            ->timeout($timeout ?? max(1, (int) ($this->config['timeout'] ?? 120)))
            ->withHeaders(array_filter($this->config['headers'] ?? [], filled(...)))
            ->when($key !== '', static fn (PendingRequest $client) => $client->withToken($key))
            ->withOptions(['allow_redirects' => false])
            ->withResponseMiddleware($this->failOnRedirect(...));
    }

    protected function endpointUrl(string $endpoint): string
    {
        $base = rtrim((string) ($this->config['url'] ?? 'https://inference.hetzner.com/v1'), '/');

        if (! str_ends_with($base, '/v1')) {
            $base .= '/v1';
        }

        return $base.'/'.ltrim((string) preg_replace('#^/?v1/#', '', $endpoint), '/');
    }
}
