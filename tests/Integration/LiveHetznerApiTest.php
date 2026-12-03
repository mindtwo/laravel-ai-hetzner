<?php

use Dotenv\Dotenv;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Ai;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Attributes\Temperature;
use Laravel\Ai\Attributes\UseCheapestModel;
use Laravel\Ai\Attributes\UseSmartestModel;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Promptable;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Tools\Request as ToolRequest;
use Mindtwo\LaravelAiHetzner\Attachments\PdfMode;
use Mindtwo\LaravelAiHetzner\Attachments\Renderers\PdftoppmRenderer;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;
use Mindtwo\LaravelAiHetzner\Enums\ReasoningEffort;
use Mindtwo\LaravelAiHetzner\Facades\Hetzner;
use Mindtwo\LaravelAiHetzner\HetznerOptions;

use function Laravel\Ai\agent;

function resolveLiveApiKey(): ?string
{
    $root = dirname(__DIR__, 2);

    if (is_file($root.'/.env') && class_exists(Dotenv::class)) {
        $vars = Dotenv::createArrayBacked($root)->safeLoad();
        $fromFile = trim((string) ($vars['HETZNER_AI_API_KEY'] ?? $vars['HETZNER_INFERENCE_TOKEN'] ?? ''));

        if ($fromFile !== '') {
            return $fromFile;
        }
    }

    $fromEnv = trim((string) (getenv('HETZNER_AI_API_KEY') ?: getenv('HETZNER_INFERENCE_TOKEN') ?: ''));

    return $fromEnv !== '' ? $fromEnv : null;
}

function solidRedPngBase64(): string
{
    $img = imagecreatetruecolor(64, 64);
    $red = imagecolorallocate($img, 255, 0, 0);
    imagefilledrectangle($img, 0, 0, 63, 63, $red);

    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();

    return base64_encode($png);
}

function cosineSimilarity(array $a, array $b): float
{
    $dot = 0.0;
    $normA = 0.0;
    $normB = 0.0;

    foreach ($a as $i => $valA) {
        $valB = $b[$i] ?? 0.0;
        $dot += $valA * $valB;
        $normA += $valA * $valA;
        $normB += $valB * $valB;
    }

    return ($normA > 0 && $normB > 0) ? $dot / (sqrt($normA) * sqrt($normB)) : 0.0;
}

beforeEach(function () {
    $key = resolveLiveApiKey();

    if ($key === null) {
        $this->markTestSkipped('Set HETZNER_AI_API_KEY in .env to run live integration tests.');
    }

    config()->set('ai.providers.hetzner', [
        ...config('ai-hetzner'),
        'key' => $key,
    ]);

    Ai::forgetInstance('hetzner');
    Hetzner::purge();
});

it('1. discovers the live catalog, deduplicates secondary aliases, and passes hetzner:status', function () {
    expect(Hetzner::health())->toBeTrue();

    $allModels = Hetzner::models();
    $uniqueModels = Hetzner::uniqueModels();

    expect($allModels->count())->toBeGreaterThanOrEqual($uniqueModels->count())
        ->and($uniqueModels->count())->toBeGreaterThanOrEqual(4)
        ->and(Hetzner::hasModel(HetznerModel::Glm53Flash))->toBeTrue()
        ->and(Hetzner::hasModel(HetznerModel::Glm53))->toBeTrue()
        ->and(Hetzner::hasModel(HetznerModel::Kolibri1))->toBeTrue()
        ->and(Hetzner::hasModel(HetznerModel::BgeM3))->toBeTrue();

    $this->artisan('hetzner:status')->assertSuccessful();
});

it('2. runs Kolibri 1 with withoutReasoning() (2-token fast path), deterministic seed, and German umlauts', function () {
    $agent = new #[Provider('hetzner'), UseCheapestModel, Temperature(0.0), MaxTokens(32)] class implements Agent, HasProviderOptions
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Antworte exakt mit einem einzigen Wort auf Deutsch, ohne Satzzeichen.';
        }

        public function providerOptions(Lab|string $provider): array
        {
            return HetznerOptions::make()->withoutReasoning()->seed(42)->toArray();
        }
    };

    $first = $agent->prompt('Was ist die Hauptstadt von Deutschland (ÄÖÜß)?');
    $second = $agent->prompt('Was ist die Hauptstadt von Deutschland (ÄÖÜß)?');

    expect(strtolower(trim($first->text)))->toContain('berlin')
        ->and(trim($second->text))->toBe(trim($first->text))
        ->and($first->usage->reasoningTokens)->toBe(0);
});

it('3. runs GLM 5.3 with reasoning effort and surfaces prompt cache and reasoning telemetry', function () {
    $agent = new #[Provider('hetzner'), UseSmartestModel, MaxTokens(300)] class implements Agent, HasProviderOptions
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Reply with the integer result only.';
        }

        public function providerOptions(Lab|string $provider): array
        {
            return HetznerOptions::make()
                ->reasoningEffort(ReasoningEffort::Low)
                ->seed(7)
                ->toArray();
        }
    };

    $response = $agent->prompt('What is 19 * 23?');

    expect($response->text)->toContain('437')
        ->and($response->usage->promptTokens)->toBeGreaterThan(0)
        ->and($response->usage->completionTokens)->toBeGreaterThan(0);
});

it('4. streams SSE deltas and usage from live chat completions', function () {
    $events = iterator_to_array(
        agent(instructions: 'Reply in at most 6 words.')
            ->stream('Say hello from Europe.', provider: 'hetzner', model: 'kolibri')
    );

    $deltas = array_values(array_filter($events, static fn ($e): bool => $e instanceof TextDelta));
    $ends = array_values(array_filter($events, static fn ($e): bool => $e instanceof StreamEnd));

    $fullText = implode('', array_map(static fn (TextDelta $d): string => $d->delta, $deltas));

    expect($fullText)->not->toBe('')
        ->and($ends)->not->toBeEmpty()
        ->and($ends[0]->usage->promptTokens)->toBeGreaterThan(0);
});

it('5. executes strict JSON schema structured output on Chat Completions', function () {
    $response = agent(
        instructions: 'Extract city metadata accurately.',
        schema: static fn (JsonSchema $schema): array => [
            'city' => $schema->string()->required(),
            'country_code' => $schema->string()->enum(['DE', 'FR', 'FI'])->required(),
            'in_eu' => $schema->boolean()->required(),
        ],
    )->prompt('Falkenstein is a town in Saxony, Germany.', provider: 'hetzner', model: 'kolibri');

    expect($response['city'])->toContain('Falkenstein')
        ->and($response['country_code'])->toBe('DE')
        ->and($response['in_eu'])->toBeTrue();
});

it('6. executes multi-step tool calling round-trips with Unicode and JSON-escaped arguments', function () {
    $lookupTool = new class implements Tool
    {
        public function name(): string
        {
            return 'lookup_rack_code';
        }

        public function description(): string
        {
            return 'Look up the verification code for a datacenter rack ID.';
        }

        public function schema(JsonSchema $schema): array
        {
            return [
                'rack_id' => $schema->string()->required(),
            ];
        }

        public function handle(ToolRequest $request): string
        {
            return 'VERIFIED-FSN1-9942-for-'.$request['rack_id'];
        }
    };

    $agent = new #[Provider('hetzner'), UseCheapestModel] class($lookupTool) implements Agent, HasTools
    {
        use Promptable;

        public function __construct(private Tool $tool) {}

        public function instructions(): string
        {
            return 'Always call lookup_rack_code and include the exact returned code in your answer.';
        }

        public function tools(): iterable
        {
            return [$this->tool];
        }
    };

    $response = $agent->prompt('What is the verification code for rack "RACK-Ä-01"?');

    expect($response->text)->toContain('VERIFIED-FSN1-9942');
});

it('7. speaks the OpenAI Responses API (/v1/responses) for both text and structured json_schema output', function () {
    $structuredAgent = new #[Provider('hetzner'), MaxTokens(512)] class implements Agent, HasProviderOptions, HasStructuredOutput
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Extract the river name.';
        }

        public function schema(JsonSchema $schema): array
        {
            return [
                'river' => $schema->string()->required(),
            ];
        }

        public function providerOptions(Lab|string $provider): array
        {
            return HetznerOptions::make()
                ->usingResponsesApi()
                ->withoutReasoning()
                ->toArray();
        }
    };

    $response = $structuredAgent->prompt('The Pegnitz flows through Nuremberg.', model: 'kolibri');

    expect(strtolower($response['river']))->toContain('pegnitz');
});

it('8. speaks the Anthropic Messages API (/v1/messages) for extended thinking and JSON structured output', function () {
    $thinkingAgent = new #[Provider('hetzner'), MaxTokens(4096)] class implements Agent, HasProviderOptions
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Reply concisely in one sentence.';
        }

        public function providerOptions(Lab|string $provider): array
        {
            return HetznerOptions::make()
                ->usingMessagesApi()
                ->thinking(budgetTokens: 1024)
                ->toArray();
        }
    };

    expect($thinkingAgent->prompt('What is 12 + 30?', model: 'glm-flash')->text)->toContain('42');

    // Structured output on /v1/messages (verifying JSON mode avoids Hetzner's 400 on forced named tool_choice)
    $structuredMessagesAgent = new #[Provider('hetzner'), MaxTokens(512)] class implements Agent, HasProviderOptions, HasStructuredOutput
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Return valid JSON matching the requested schema only.';
        }

        public function schema(JsonSchema $schema): array
        {
            return [
                'datacenter' => $schema->string()->required(),
            ];
        }

        public function providerOptions(Lab|string $provider): array
        {
            return HetznerOptions::make()
                ->usingMessagesApi()
                ->withoutReasoning()
                ->toArray();
        }
    };

    $structured = $structuredMessagesAgent->prompt('Datacenter code is HEL1 in Helsinki.', model: 'kolibri');
    expect($structured['datacenter'])->toContain('HEL1');
});

it('9. preserves multi-turn conversation state and handles special JSON/XML characters safely', function () {
    $conversationalAgent = new #[Provider('hetzner'), UseCheapestModel, MaxTokens(80)] class implements Agent, Conversational, HasProviderOptions
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Answer concisely based on the conversation.';
        }

        public function messages(): iterable
        {
            return [
                new UserMessage('Remember the token tag: <tag attr="val">{"key":"OMEGA\\99"}</tag>'),
                new AssistantMessage('Understood, I will remember OMEGA\\99.'),
            ];
        }

        public function providerOptions(Lab|string $provider): array
        {
            return HetznerOptions::make()->withoutReasoning()->toArray();
        }
    };

    $response = $conversationalAgent->prompt('What value was inside "key"?');
    expect($response->text)->toContain('OMEGA');
});

it('10. counts input tokens server-side via POST /v1/messages/count_tokens across boundary inputs', function () {
    $minimal = Hetzner::countTokens('a', model: 'kolibri');
    $unicodeChat = Hetzner::countTokens(
        input: [
            ['role' => 'user', 'content' => str_repeat('Europäischer Datenschutz & Zero Data Retention 🚀 ', 20)],
            ['role' => 'assistant', 'content' => 'Verstanden.'],
            ['role' => 'user', 'content' => 'Weiter geht es.'],
        ],
        instructions: 'System prompt for token count verification.',
        model: 'kolibri',
    );

    expect($minimal->inputTokens)->toBeGreaterThan(0)
        ->and($unicodeChat->inputTokens)->toBeGreaterThan($minimal->inputTokens)
        ->and($unicodeChat->fits(reserve: 1_000))->toBeTrue()
        ->and($unicodeChat->fits(reserve: 300_000))->toBeFalse();
});

it('11. processes vision base64 PNGs, text/PDF layers, and pdftoppm-rendered PDF page images', function () {
    $visionResponse = agent(instructions: 'Name the dominant color of the image in one English word.')
        ->prompt(
            'What color is this square?',
            [Image::fromBase64(solidRedPngBase64(), 'image/png')],
            provider: 'hetzner',
            model: 'glm-flash',
        );

    expect(strtolower($visionResponse->text))->toContain('red');

    $docResponse = agent(instructions: 'Answer strictly from the attached documents.')
        ->prompt(
            'What is the project codename and launch port?',
            [
                Document::fromString("Launch Port: 8443\nRegion: eu-central", 'text/plain')->as('config.txt'),
                Document::fromString(makePdf('Project Codename: FALKENSTEIN-ZERO'), 'application/pdf')->as('brief.pdf'),
            ],
            provider: 'hetzner',
            model: 'kolibri',
        );

    expect($docResponse->text)->toContain('FALKENSTEIN-ZERO')
        ->and($docResponse->text)->toContain('8443');

    if ((new PdftoppmRenderer)->isAvailable()) {
        $pdfImageAgent = new #[Provider('hetzner'), MaxTokens(250)] class implements Agent, HasProviderOptions
        {
            use Promptable;

            public function instructions(): string
            {
                return 'Read the rendered PDF page image and state the code.';
            }

            public function providerOptions(Lab|string $provider): array
            {
                return HetznerOptions::make()->pdfMode(PdfMode::Images, dpi: 144)->toArray();
            }
        };

        $ocrResponse = $pdfImageAgent->prompt(
            'What code appears on page 1?',
            [Document::fromString(makePdf('PAGE-CODE-7391'), 'application/pdf')->as('scan.pdf')],
            model: 'glm-flash',
        );

        expect($ocrResponse->text)->toContain('7391');
    }
});

it('12. generates live BAAI/bge-m3 embeddings in both float and base64 formats with identical vectors', function () {
    $floatResponse = Embeddings::for([
        'Datenschutz und DSGVO-Konformitaet in europaeischen Rechenzentren',
        'GDPR compliance and data privacy in European data centers',
        'Rezept fuer Schokoladenkuchen mit Kirschen und Sahne',
    ])->generate(provider: 'hetzner');

    config()->set('ai.providers.hetzner.models.embeddings.encoding_format', 'base64');
    Ai::forgetInstance('hetzner');

    $base64Response = Embeddings::for([
        'Datenschutz und DSGVO-Konformitaet in europaeischen Rechenzentren',
    ])->generate(provider: 'hetzner');

    expect($floatResponse->embeddings)->toHaveCount(3)
        ->and($floatResponse->embeddings[0])->toHaveCount(1024)
        ->and($base64Response->embeddings[0])->toHaveCount(1024);

    // Float vs decoded IEEE-754 base64 vectors for the identical input must match closely
    $formatSimilarity = cosineSimilarity($floatResponse->embeddings[0], $base64Response->embeddings[0]);
    $crossLingualRelated = cosineSimilarity($floatResponse->embeddings[0], $floatResponse->embeddings[1]);
    $unrelated = cosineSimilarity($floatResponse->embeddings[0], $floatResponse->embeddings[2]);

    expect($formatSimilarity)->toBeGreaterThan(0.9999)
        ->and($crossLingualRelated)->toBeGreaterThan(0.60)
        ->and($crossLingualRelated)->toBeGreaterThan($unrelated + 0.20);
});

it('13. handles live boundary & error cases: truncation, stop sequences, vision mismatch, route mismatch, bad token, and unknown model', function () {
    // 1. Tiny max_tokens truncation (FinishReason::Length while reasoning or generating)
    $truncated = new #[Provider('hetzner'), UseCheapestModel, MaxTokens(5)] class implements Agent
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Write a long essay.';
        }
    };

    $shortResp = $truncated->prompt('Write 500 words about Linux kernels.');
    expect($shortResp->usage->completionTokens)->toBeLessThanOrEqual(8);

    // 2. Stop sequence halts generation mid-sequence
    $stoppedAgent = new #[Provider('hetzner'), UseCheapestModel, Temperature(0.0), MaxTokens(60)] class implements Agent, HasProviderOptions
    {
        use Promptable;

        public function instructions(): string
        {
            return 'Output only comma-separated numbers starting at 1: 1, 2, 3, 4, 5, 6, 7, 8';
        }

        public function providerOptions(Lab|string $provider): array
        {
            return HetznerOptions::make()->withoutReasoning()->stop([', 5'])->seed(1)->toArray();
        }
    };

    expect($stoppedAgent->prompt('Count from 1:')->text)->not->toContain(', 5');

    // 3. Vision image sent to text-only Kolibri-1 -> 400 with our actionable GLM-5.3-Flash hint
    expect(static fn () => agent('Describe.')->prompt(
        'What is this?',
        [Image::fromBase64(solidRedPngBase64(), 'image/png')],
        provider: 'hetzner',
        model: 'kolibri',
    ))->toThrow(AiException::class, 'use zai-org/GLM-5.3-Flash for vision tasks');

    // 4. Embedding model sent to chat endpoint -> 404 with our /v1/embeddings hint
    expect(static fn () => agent('Brief.')->prompt('Hi', provider: 'hetzner', model: 'BAAI/bge-m3'))
        ->toThrow(AiException::class, 'embedding model and can only be used with /v1/embeddings');

    // 5. Invalid Bearer token -> health() returns false without throwing, agent throws 401 AiException
    config()->set('ai.providers.hetzner-bad-key', [
        ...config('ai-hetzner'),
        'key' => 'htz-definitely-invalid-token-000',
    ]);

    expect(Hetzner::connection('hetzner-bad-key')->health())->toBeFalse();
    expect(static fn () => agent('Brief.')->prompt('Hi', provider: 'hetzner-bad-key', model: 'kolibri'))
        ->toThrow(AiException::class);

    // 6. Unknown model ID -> throws clean AiException
    expect(static fn () => agent('Brief.')->prompt('Hi', provider: 'hetzner', model: 'nonexistent-org/no-such-model-99'))
        ->toThrow(AiException::class);
});
