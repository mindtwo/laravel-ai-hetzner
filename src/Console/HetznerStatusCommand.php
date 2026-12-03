<?php

namespace Mindtwo\LaravelAiHetzner\Console;

use Illuminate\Console\Command;
use Mindtwo\LaravelAiHetzner\Attachments\AttachmentOptions;
use Mindtwo\LaravelAiHetzner\Attachments\Renderers\ImagickRenderer;
use Mindtwo\LaravelAiHetzner\Attachments\Renderers\PdftoppmRenderer;
use Mindtwo\LaravelAiHetzner\Client\HetznerManager;
use Mindtwo\LaravelAiHetzner\Client\ModelInfo;
use Mindtwo\LaravelAiHetzner\Support\ConnectionConfig;
use Smalot\PdfParser\Parser;
use Throwable;

class HetznerStatusCommand extends Command
{
    protected $signature = 'hetzner:status {connection=hetzner : The ai.providers connection to inspect}';

    protected $description = 'Inspect a Hetzner Inference API connection: token, reachability, served models, and attachment tooling';

    public function handle(HetznerManager $manager): int
    {
        try {
            $client = $manager->connection((string) $this->argument('connection'));
            $config = ConnectionConfig::resolve(
                (array) config('ai.providers.'.$client->connection),
                (array) config('ai-hetzner'),
            );
            $attachments = AttachmentOptions::fromArray(is_array($config['attachments'] ?? null) ? $config['attachments'] : []);
            $mode = $client->apiMode();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $hasToken = trim((string) ($config['key'] ?? '')) !== '';
        $healthy = false;
        $models = collect();
        $failure = 'missing token';

        if ($hasToken) {
            try {
                $models = $client->uniqueModels();
                $healthy = true;
            } catch (Throwable $e) {
                $failure = $e->getMessage();
            }
        }

        $embeddingsModel = $client->resolveModel((string) data_get($config, 'models.embeddings.default', 'BAAI/bge-m3'));
        $defaultModelServed = $models->contains(fn (ModelInfo $m): bool => $m->matches($client->model()));
        $embeddingsModelServed = $models->contains(fn (ModelInfo $m): bool => $m->matches($embeddingsModel));
        $unavailable = $healthy ? ' <error>not served</error>' : ' <comment>unverified</comment>';

        $rows = [
            ['Connection', $client->connection],
            ['Base URL', ConnectionConfig::baseUrl((string) ($config['url'] ?? ''))],
            ['Wire API', $mode->value],
            ['Inference Token', $hasToken ? '<info>configured</info>' : '<error>missing</error>'],
            ['API Reachability', $healthy ? '<info>ok</info>' : '<error>'.$failure.'</error>'],
            ['Available Models', $healthy ? ($models->isEmpty() ? '(none)' : $models->map(
                static fn (ModelInfo $m): string => $m->contextWindow !== null
                    ? sprintf('%s (%s tokens)', $m->canonicalId, number_format($m->contextWindow))
                    : $m->canonicalId
            )->implode(', ')) : '(unverified)'],
        ];

        $rows[] = [
            'Default Text Model',
            $client->model().($defaultModelServed ? ' <info>served</info>' : $unavailable),
        ];
        $rows[] = [
            'Embeddings Model',
            $embeddingsModel.($embeddingsModelServed ? ' <info>served</info>' : $unavailable),
        ];
        $rows[] = ['Remote Image Inlining', $attachments->inlineRemoteImages ? 'enabled (base64)' : 'disabled'];
        $rows[] = ['PDF Mode', $attachments->pdf->value];
        $rows[] = ['PDF Text (smalot/pdfparser)', class_exists(Parser::class) ? 'installed' : 'not installed'];
        $rows[] = ['PDF Images: pdftoppm', (new PdftoppmRenderer($attachments->pdftoppm))->isAvailable() ? 'available' : 'not found'];
        $rows[] = [
            'PDF Images: imagick',
            (new ImagickRenderer)->isAvailable()
                ? 'available'
                : (extension_loaded('imagick') ? 'not usable (check Ghostscript and ImageMagick policy.xml)' : 'not installed'),
        ];

        $this->table(['Check', 'Status'], $rows);

        return $hasToken && $healthy && $defaultModelServed ? self::SUCCESS : self::FAILURE;
    }
}
