<?php

namespace Mindtwo\LaravelAiHetzner\Prism;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Mindtwo\LaravelAiHetzner\Attachments\AttachmentOptions;
use Mindtwo\LaravelAiHetzner\Attachments\DocumentConverter;
use Mindtwo\LaravelAiHetzner\Attachments\ImageInliner;
use Mindtwo\LaravelAiHetzner\Concerns\FailsOnRedirect;
use Mindtwo\LaravelAiHetzner\Enums\ApiMode;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;
use Mindtwo\LaravelAiHetzner\Prism\Handlers\ChatStream;
use Mindtwo\LaravelAiHetzner\Prism\Handlers\ChatStructured;
use Mindtwo\LaravelAiHetzner\Prism\Handlers\ChatText;
use Mindtwo\LaravelAiHetzner\Prism\Handlers\Embeddings;
use Mindtwo\LaravelAiHetzner\Prism\Handlers\MessagesStream;
use Mindtwo\LaravelAiHetzner\Prism\Handlers\MessagesStructured;
use Mindtwo\LaravelAiHetzner\Prism\Handlers\MessagesText;
use Mindtwo\LaravelAiHetzner\Prism\Handlers\ResponsesStream;
use Mindtwo\LaravelAiHetzner\Prism\Handlers\ResponsesStructured;
use Mindtwo\LaravelAiHetzner\Prism\Handlers\ResponsesText;
use Prism\Prism\Concerns\InitializesClient;
use Prism\Prism\Embeddings\Request as EmbeddingsRequest;
use Prism\Prism\Embeddings\Response as EmbeddingsResponse;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismProviderOverloadedException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismRequestTooLargeException;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;

class Hetzner extends Provider
{
    use FailsOnRedirect;
    use InitializesClient;

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $defaultOptions
     */
    public function __construct(
        #[\SensitiveParameter] public readonly string $apiKey,
        public readonly string $url = 'https://inference.hetzner.com/v1',
        public readonly ApiMode $apiMode = ApiMode::Chat,
        public readonly string $anthropicVersion = '2023-06-01',
        #[\SensitiveParameter] public readonly array $headers = [],
        public readonly array $defaultOptions = [],
        public readonly AttachmentOptions $attachments = new AttachmentOptions,
        protected DocumentConverter $documents = new DocumentConverter,
        protected ImageInliner $images = new ImageInliner,
    ) {}

    #[\Override]
    public function text(TextRequest $request): TextResponse
    {
        $mode = $this->prepare($request);
        $client = $this->client($request->clientOptions(), $request->clientRetry(), mode: $mode);

        return match ($mode) {
            ApiMode::Chat => (new ChatText($client))->handle($request),
            ApiMode::Responses => (new ResponsesText($client))->handle($request),
            ApiMode::Messages => (new MessagesText($client, $request))->handle(),
        };
    }

    #[\Override]
    public function structured(StructuredRequest $request): StructuredResponse
    {
        $mode = $this->prepare($request);
        $client = $this->client($request->clientOptions(), $request->clientRetry(), mode: $mode);

        return match ($mode) {
            ApiMode::Chat => (new ChatStructured($client))->handle($request),
            ApiMode::Responses => (new ResponsesStructured($client))->handle($request),
            ApiMode::Messages => (new MessagesStructured($client, $request))->handle(),
        };
    }

    #[\Override]
    public function stream(TextRequest $request): Generator
    {
        $mode = $this->prepare($request);
        $client = $this->client($request->clientOptions(), $request->clientRetry(), mode: $mode);

        return match ($mode) {
            ApiMode::Chat => (new ChatStream($client))->handle($request),
            ApiMode::Responses => (new ResponsesStream($client))->handle($request),
            ApiMode::Messages => (new MessagesStream($client))->handle($request),
        };
    }

    #[\Override]
    public function embeddings(EmbeddingsRequest $request): EmbeddingsResponse
    {
        $this->ensureAuthenticated();

        return (new Embeddings($this->client($request->clientOptions(), $request->clientRetry())))->handle($request);
    }

    public function handleRequestException(string $model, RequestException $e): never
    {
        $status = $e->response->getStatusCode();
        $message = $this->extractErrorMessage($e->response);

        if ($status === 429) {
            if ($this->indicatesConsumptionCapExceeded($message)) {
                throw PrismException::providerResponseError(sprintf(
                    'Hetzner monthly consumption cap / quota exceeded for model [%s] (429): %s',
                    $model,
                    $message,
                ));
            }

            $retryAfter = $e->response->header('Retry-After');

            throw PrismRateLimitedException::make(
                rateLimits: [],
                retryAfter: $retryAfter !== '' ? (int) $retryAfter : null,
            );
        }

        match ($status) {
            401 => throw PrismException::providerResponseError(sprintf(
                'Hetzner rejected the request (401): %s. Check your HETZNER_AI_API_KEY (Bearer token) and verify that model [%s] is valid.',
                $message,
                $model,
            )),
            403 => throw PrismException::providerResponseError(sprintf(
                'Hetzner denied access (403): %s',
                $message,
            )),
            400, 404, 422 => throw PrismException::providerResponseError(sprintf(
                'Hetzner rejected the request for model [%s] (%d): %s%s',
                $model,
                $status,
                $message,
                $this->contextualErrorHint($status, $model, $message),
            )),
            413 => throw PrismRequestTooLargeException::make('Hetzner (32 MiB limit)'),
            502, 503, 504, 529 => throw PrismProviderOverloadedException::make('Hetzner'),
            default => throw PrismException::providerRequestErrorWithDetails(
                provider: 'Hetzner',
                statusCode: $status,
                errorType: is_array($e->response->json()) ? data_get($e->response->json(), 'error.type') : null,
                errorMessage: $message,
                previous: $e,
            ),
        };
    }

    /**
     * Prepare attachments, options, and API mode for a text or structured request.
     */
    protected function prepare(TextRequest|StructuredRequest $request): ApiMode
    {
        $this->ensureAuthenticated();

        $agentOptions = $request->providerOptions() ?? [];

        $mode = isset($agentOptions['api'])
            ? ApiMode::parse($agentOptions['api'])
            : $this->apiMode;
        unset($agentOptions['api']);

        $attachmentOverrides = $agentOptions['attachments'] ?? [];
        unset($agentOptions['attachments']);

        $attachmentOptions = $this->attachments->merge(
            is_array($attachmentOverrides) ? $attachmentOverrides : ['pdf' => $attachmentOverrides]
        );

        $this->images->inlineMessages($request->messages(), $attachmentOptions);
        $this->documents->convertMessages($request->messages(), $attachmentOptions);

        $mergedOptions = $this->mergeAndNormalizeOptions($request->model(), $mode, $agentOptions);
        $request->withProviderOptions($mergedOptions);

        return $mode;
    }

    /**
     * Merge connection defaults beneath agent options and normalize reasoning fields per wire protocol.
     *
     * @param  array<string, mixed>  $agentOptions
     * @return array<string, mixed>
     */
    protected function mergeAndNormalizeOptions(string $model, ApiMode $mode, array $agentOptions): array
    {
        $defaults = $this->defaultOptions;
        $knownModel = HetznerModel::resolve($model);

        // Strip global reasoning defaults when targeting a non-reasoning model such as Kolibri 1.
        if ($knownModel !== null && ! $knownModel->supportsReasoning()) {
            unset($defaults['reasoning_effort'], $defaults['reasoning']);
        }

        $options = array_replace_recursive($defaults, $agentOptions);

        return match ($mode) {
            ApiMode::Chat => $this->normalizeForChat($options),
            ApiMode::Responses => $this->normalizeForResponses($options),
            ApiMode::Messages => $this->normalizeForMessages($options),
        };
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function normalizeForChat(array $options): array
    {
        if (! isset($options['reasoning_effort']) && is_string(data_get($options, 'reasoning.effort'))) {
            $options['reasoning_effort'] = data_get($options, 'reasoning.effort');
        }

        unset($options['reasoning'], $options['thinking']);

        return $options;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function normalizeForResponses(array $options): array
    {
        if (isset($options['reasoning_effort']) && ! isset($options['reasoning'])) {
            $options['reasoning'] = ['effort' => $options['reasoning_effort']];
        }

        unset($options['reasoning_effort'], $options['thinking']);

        return $options;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function normalizeForMessages(array $options): array
    {
        if (isset($options['reasoning_effort']) && ! isset($options['thinking'])) {
            $effort = strtolower((string) $options['reasoning_effort']);

            if ($effort !== 'none') {
                $budget = match ($effort) {
                    'low' => 1024,
                    'high' => 8192,
                    default => 4096,
                };

                $options['thinking'] = [
                    'enabled' => true,
                    'budgetTokens' => $budget,
                ];
            }
        }

        unset($options['reasoning_effort'], $options['reasoning']);

        return $options;
    }

    protected function ensureAuthenticated(): void
    {
        if (trim($this->apiKey) === '') {
            throw PrismException::providerResponseError(
                'No Hetzner Inference Token configured. Set HETZNER_AI_API_KEY (or HETZNER_INFERENCE_TOKEN) in your environment.'
            );
        }
    }

    protected function extractErrorMessage(Response $response): string
    {
        $json = $response->json();

        if (is_array($json)) {
            $message = data_get($json, 'error.message') ?? data_get($json, 'message');

            if (is_array($message)) {
                return implode(', ', array_map('strval', $message));
            }

            if (is_string($message) && trim($message) !== '') {
                return trim($message);
            }
        }

        $plain = trim($response->body());

        return $plain !== '' ? $plain : ($response->reason() ?: 'Unknown error');
    }

    protected function indicatesConsumptionCapExceeded(string $message): bool
    {
        $lower = strtolower($message);

        foreach (['consumption', 'spending', 'cost cap', 'monthly cap', 'budget', 'quota'] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    protected function contextualErrorHint(int $status, string $model, string $message): string
    {
        $known = HetznerModel::resolve($model);

        if ($status === 404 && $known?->isEmbedding()) {
            return ' (Model ['.$model.'] is an embedding model and can only be used with /v1/embeddings.)';
        }

        if ($status === 400 && $known !== null && ! $known->supportsVision()) {
            $lower = strtolower($message);

            if (str_contains($lower, 'image') || str_contains($lower, 'multimodal') || str_contains($lower, 'vision')) {
                return ' (Model ['.$model.'] is text-only; use zai-org/GLM-5.3-Flash for vision tasks.)';
            }
        }

        return '';
    }

    /**
     * Build the HTTP client. Note: Hetzner requires `Authorization: Bearer` across ALL endpoints,
     * including `/v1/messages` (it explicitly rejects Anthropic's `x-api-key` header).
     *
     * @param  array<string, mixed>  $options
     * @param  array<mixed>  $retry
     */
    protected function client(array $options = [], array $retry = [], ?string $baseUrl = null, ApiMode $mode = ApiMode::Chat): PendingRequest
    {
        $headers = $this->headers;

        if ($mode === ApiMode::Messages && ! isset($headers['anthropic-version'])) {
            $headers['anthropic-version'] = $this->anthropicVersion;
        }

        return $this->baseClient()
            ->withHeaders($headers)
            ->withToken($this->apiKey)
            ->withOptions(['allow_redirects' => false, ...$options])
            ->withResponseMiddleware($this->failOnRedirect(...))
            ->when($retry !== [], static fn (PendingRequest $client) => $client->retry(...$retry))
            ->baseUrl($baseUrl ?? $this->url);
    }
}
