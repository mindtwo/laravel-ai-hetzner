<?php

namespace Mindtwo\LaravelAiHetzner;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use Mindtwo\LaravelAiHetzner\Attachments\PdfMode;
use Mindtwo\LaravelAiHetzner\Enums\ApiMode;
use Mindtwo\LaravelAiHetzner\Enums\ReasoningEffort;

/**
 * Fluent builder for per-agent Hetzner Inference API provider options.
 *
 * @implements Arrayable<string, mixed>
 */
class HetznerOptions implements Arrayable, JsonSerializable
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        protected array $options = [],
    ) {}

    /**
     * Create a new fluent options builder instance.
     *
     * @param  array<string, mixed>  $options
     */
    public static function make(array $options = []): self
    {
        return new self($options);
    }

    /**
     * Select the wire protocol ("chat", "responses", or "messages") for this request.
     */
    public function api(ApiMode|string $mode): self
    {
        $this->options['api'] = ApiMode::parse($mode)->value;

        return $this;
    }

    /**
     * Route the request through Hetzner's OpenAI Chat Completions endpoint (`/v1/chat/completions`).
     */
    public function usingChatCompletions(): self
    {
        return $this->api(ApiMode::Chat);
    }

    /**
     * Route the request through Hetzner's OpenAI Responses endpoint (`/v1/responses`).
     */
    public function usingResponsesApi(): self
    {
        return $this->api(ApiMode::Responses);
    }

    /**
     * Route the request through Hetzner's Anthropic Messages endpoint (`/v1/messages`).
     */
    public function usingMessagesApi(): self
    {
        return $this->api(ApiMode::Messages);
    }

    /**
     * Configure reasoning effort ("none", "low", "medium", or "high") on chat models.
     */
    public function reasoningEffort(ReasoningEffort|string $effort): self
    {
        $this->options['reasoning_effort'] = $effort instanceof ReasoningEffort
            ? $effort->value
            : $effort;

        return $this;
    }

    /**
     * Disable chain-of-thought reasoning (`reasoning_effort: "none"`) for low-latency answers.
     */
    public function withoutReasoning(): self
    {
        return $this->reasoningEffort(ReasoningEffort::None);
    }

    /**
     * Enable Anthropic-compatible extended thinking (when using the `messages` API mode).
     */
    public function thinking(int $budgetTokens = 2048): self
    {
        $this->options['thinking'] = [
            'enabled' => true,
            'budgetTokens' => $budgetTokens,
        ];

        return $this;
    }

    /**
     * Set a deterministic seed for reproducible completions (supported by GLM-5.3, GLM-5.3 Flash, Kolibri 1).
     */
    public function seed(int $seed): self
    {
        $this->options['seed'] = $seed;

        return $this;
    }

    /**
     * Specify custom stop sequences.
     *
     * @param  string|list<string>  $stop
     */
    public function stop(string|array $stop): self
    {
        $this->options['stop'] = $stop;

        return $this;
    }

    /**
     * Set nucleus sampling (`top_p`).
     */
    public function topP(float $topP): self
    {
        $this->options['top_p'] = $topP;

        return $this;
    }

    /**
     * Enable token log-probabilities in Chat Completions responses.
     */
    public function logprobs(bool $enabled = true, ?int $topLogprobs = null): self
    {
        $this->options['logprobs'] = $enabled;

        if ($topLogprobs !== null) {
            $this->options['top_logprobs'] = $topLogprobs;
        }

        return $this;
    }

    /**
     * Force plain JSON object output (`response_format: {"type": "json_object"}`).
     */
    public function jsonObject(): self
    {
        $this->options['response_format'] = ['type' => 'json_object'];

        return $this;
    }

    /**
     * Override PDF & media attachment handling for this agent.
     */
    public function pdfMode(PdfMode|string $mode, ?int $maxPages = null, ?int $dpi = null, ?string $renderer = null): self
    {
        $attachments = is_array($this->options['attachments'] ?? null) ? $this->options['attachments'] : [];
        $attachments['pdf'] = $mode instanceof PdfMode ? $mode->value : $mode;

        if ($maxPages !== null) {
            $attachments['max_pages'] = $maxPages;
        }

        if ($dpi !== null) {
            $attachments['dpi'] = $dpi;
        }

        if ($renderer !== null) {
            $attachments['renderer'] = $renderer;
        }

        $this->options['attachments'] = $attachments;

        return $this;
    }

    /**
     * Control whether remote image URLs are automatically downloaded and base64-inlined.
     */
    public function inlineRemoteImages(bool $inline = true): self
    {
        $attachments = is_array($this->options['attachments'] ?? null) ? $this->options['attachments'] : [];
        $attachments['inline_remote_images'] = $inline;
        $this->options['attachments'] = $attachments;

        return $this;
    }

    /**
     * Set an arbitrary raw request body parameter.
     */
    public function with(string $key, mixed $value): self
    {
        $this->options[$key] = $value;

        return $this;
    }

    /**
     * Convert the options instance to an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->options;
    }

    /**
     * Specify data which should be serialized to JSON.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
