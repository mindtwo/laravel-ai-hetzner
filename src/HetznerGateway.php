<?php

namespace Mindtwo\LaravelAiHetzner;

use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Gateway\EmbeddingGateway;
use Laravel\Ai\Contracts\Gateway\StepTextGateway;
use Laravel\Ai\Contracts\Providers\EmbeddingProvider;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Providers\Provider;
use Laravel\Ai\Providers\Tools\ProviderTool;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\EmbeddingsResponse;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\ToolChoice;
use Laravel\Ai\Tools\ToolNameResolver;
use Mindtwo\LaravelAiHetzner\Enums\ApiMode;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;
use Mindtwo\LaravelAiHetzner\Prism\Maps\LaravelExceptionMap;
use Mindtwo\LaravelAiHetzner\Prism\Maps\LaravelMessageMap;
use Mindtwo\LaravelAiHetzner\Prism\Maps\LaravelResponseMap;
use Mindtwo\LaravelAiHetzner\Prism\Maps\LaravelStreamEventMap;
use Prism\Prism\Embeddings\PendingRequest as EmbeddingsPendingRequest;
use Prism\Prism\Enums\ToolChoice as PrismToolChoice;
use Prism\Prism\Exceptions\PrismException as PrismVendorException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\RawSchema;
use Prism\Prism\Structured\PendingRequest as StructuredPendingRequest;
use Prism\Prism\Text\PendingRequest as TextPendingRequest;
use Prism\Prism\Tool as PrismTool;

class HetznerGateway implements EmbeddingGateway, StepTextGateway
{
    /**
     * Laravel AI owns the tool loop; Prism performs exactly one HTTP step.
     */
    public function generateTextStep(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): StepResponse {
        $request = $this->textRequest($provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout);

        try {
            $response = $request instanceof StructuredPendingRequest ? $request->asStructured() : $request->asText();
        } catch (ConnectionException $e) {
            throw new ProviderOverloadedException('Could not reach Hetzner provider ['.$provider->name().']: '.$e->getMessage(), previous: $e);
        } catch (PrismVendorException $e) {
            throw LaravelExceptionMap::toAiException($e, $provider, $model);
        }

        return LaravelResponseMap::toStepResponse($response, $provider);
    }

    public function generateStreamStep(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): Generator {
        $request = $this->textRequest($provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout);
        if (! $request instanceof TextPendingRequest) {
            throw new InvalidArgumentException('Streaming structured output is not supported.');
        }

        $mode = ApiMode::parse($request->providerOptions('api') ?? $provider->additionalConfiguration()['api'] ?? null);
        $text = $reasoning = '';
        $toolCalls = [];
        $finishReason = FinishReason::Unknown;
        $usage = new TextUsage;

        try {
            foreach ($request->asStream() as $prismEvent) {
                $event = LaravelStreamEventMap::toLaravelStreamEvent($invocationId, $prismEvent, $provider->name(), $model, $mode === ApiMode::Messages);

                if ($event instanceof TextDelta) {
                    $text .= $event->delta;
                } elseif ($event instanceof ReasoningDelta) {
                    $reasoning .= $event->delta;
                } elseif ($event instanceof ToolCall) {
                    $toolCalls[] = $event->toolCall;
                } elseif ($event instanceof StreamEnd) {
                    $finishReason = LaravelResponseMap::finishReason($event->reason);
                    $usage = $event->usage;
                }

                if ($event !== null && ! $event instanceof StreamEnd) {
                    yield $event;
                }
            }
        } catch (ConnectionException $e) {
            throw new ProviderOverloadedException('Could not reach Hetzner provider ['.$provider->name().']: '.$e->getMessage(), previous: $e);
        } catch (PrismVendorException $e) {
            throw LaravelExceptionMap::toAiException($e, $provider, $model);
        }

        return new StepResponse(
            text: $text,
            toolCalls: $toolCalls,
            finishReason: $toolCalls ? FinishReason::ToolCalls : $finishReason,
            usage: $usage,
            meta: new Meta($provider->name(), $provider instanceof HetznerProvider ? $provider->resolveModel($model) : $model),
            reasoning: $reasoning,
        );
    }

    /**
     * Build a single Prism request, leaving actual tool execution to Laravel AI.
     */
    protected function textRequest(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
    ): TextPendingRequest|StructuredPendingRequest {
        if (! $provider instanceof HetznerProvider) {
            throw new InvalidArgumentException('Text provider must be a Hetzner provider.');
        }

        $request = $this->configure($schema ? Prism::structured() : Prism::text(), $provider, $provider->resolveModel($model))
            ->withMaxSteps(1)
            ->withMessages(LaravelMessageMap::fromLaravelMessages(new Collection($messages))->all())
            ->withClientOptions(['timeout' => $timeout ?? $provider->defaultTimeout()]);

        if ($instructions !== null && $instructions !== '') {
            $request->withSystemPrompt($instructions);
        }

        if ($schema) {
            $request->withSchema(new RawSchema('schema_definition', (new ObjectSchema($schema))->toSchema()));
        }

        if (($providerOptions = $options?->providerOptions($provider->driver())) !== null) {
            $request->withProviderOptions($providerOptions);
        }

        if ($options?->temperature !== null) {
            $request->usingTemperature($options->temperature);
        }

        if ($options?->topP !== null) {
            $request->usingTopP($options->topP);
        }

        if ($options?->maxTokens !== null) {
            $request->withMaxTokens($options->maxTokens);
        }

        if ($tools) {
            $request->withTools(array_map($this->toolDefinition(...), $tools));
            $choice = $options?->toolChoice;
            $request->withToolChoice(match ($choice?->mode) {
                ToolChoice::none => PrismToolChoice::None,
                ToolChoice::required => PrismToolChoice::Any,
                ToolChoice::tool => $choice->toolName,
                default => PrismToolChoice::Auto,
            });
        }

        return $request;
    }

    protected function toolDefinition(Tool $tool): PrismTool
    {
        if ($tool instanceof ProviderTool) {
            throw new InvalidArgumentException('Hetzner does not support provider tools.');
        }

        // Prism requires a handler even for a single step. These definitions never invoke
        // application tools; their placeholder results are discarded in favor of the SDK loop.
        $definition = (new PrismTool)
            ->as(ToolNameResolver::resolve($tool))
            ->for((string) $tool->description())
            ->using(static fn (): string => '');

        $schema = (new ObjectSchema($tool->schema(new JsonSchemaTypeFactory)))->toSchema();

        foreach ($schema['properties'] ?? [] as $name => $property) {
            $definition->withParameter(new RawSchema($name, $property), in_array($name, $schema['required'] ?? [], true));
        }

        return $definition;
    }

    /**
     * {@inheritdoc}
     */
    public function generateEmbeddings(
        EmbeddingProvider $provider,
        string $model,
        array $inputs,
        int $dimensions,
        int $timeout = 30,
        array $providerOptions = [],
    ): EmbeddingsResponse {
        if (! $provider instanceof Provider) {
            throw new InvalidArgumentException('Embedding provider must extend ['.Provider::class.'].');
        }

        if ($provider instanceof HetznerProvider) {
            $model = $provider->resolveModel($model);
        }

        $knownModel = HetznerModel::resolve($model);

        if (
            $knownModel !== null
            && ! $knownModel->supportsCustomDimensions()
            && $knownModel->dimensions() !== null
            && $dimensions !== $knownModel->dimensions()
        ) {
            throw new InvalidArgumentException(sprintf(
                'Hetzner embedding model [%s] outputs fixed %d-dimensional vectors and does not support custom dimensions (%d requested).',
                $model,
                $knownModel->dimensions(),
                $dimensions,
            ));
        }

        if ($provider instanceof HetznerProvider) {
            if ($provider->shouldSendEmbeddingsDimensions($model, $dimensions)) {
                $providerOptions['dimensions'] = $dimensions;
            }

            if (($encodingFormat = $provider->embeddingsEncodingFormat()) !== null) {
                $providerOptions['encoding_format'] = $encodingFormat;
            }
        }

        $request = tap(
            Prism::embeddings(),
            fn ($prism) => $this->configure($prism, $provider, $model)
        )->withClientOptions([
            'timeout' => $timeout,
        ])->withProviderOptions($providerOptions);

        foreach ($inputs as $input) {
            if (! is_string($input)) {
                throw new InvalidArgumentException('Hetzner only supports text embedding inputs.');
            }

            $request->fromInput($input);
        }

        try {
            $response = $request->asEmbeddings();
        } catch (ConnectionException $e) {
            throw new ProviderOverloadedException('Could not reach Hetzner provider ['.$provider->name().']: '.$e->getMessage(), previous: $e);
        } catch (PrismVendorException $e) {
            throw LaravelExceptionMap::toAiException($e, $provider, $model);
        }

        return new EmbeddingsResponse(
            array_map(static fn ($embedding): array => array_map(floatval(...), $embedding->embedding), $response->embeddings),
            new Usage((int) ($response->usage->tokens ?? 0)),
            new Meta($provider->name(), $response->meta->model ?: $model),
        );
    }

    /**
     * Configure the pending Prism request for the custom Hetzner driver without stripping falsy config values.
     *
     * @param  TextPendingRequest|StructuredPendingRequest|EmbeddingsPendingRequest  $prism
     */
    protected function configure($prism, Provider $provider, string $model): mixed
    {
        return $prism->using(
            $provider->driver(),
            $model,
            array_filter(
                [
                    ...$provider->additionalConfiguration(),
                    'api_key' => $provider->providerCredentials()['key'] ?? '',
                ],
                static fn (mixed $value): bool => $value !== null,
            ),
        );
    }
}
