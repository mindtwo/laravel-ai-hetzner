<?php

namespace Mindtwo\LaravelAiHetzner;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\AiManager;
use Mindtwo\LaravelAiHetzner\Attachments\AttachmentOptions;
use Mindtwo\LaravelAiHetzner\Attachments\DocumentConverter;
use Mindtwo\LaravelAiHetzner\Attachments\ImageInliner;
use Mindtwo\LaravelAiHetzner\Client\HetznerManager;
use Mindtwo\LaravelAiHetzner\Console\HetznerStatusCommand;
use Mindtwo\LaravelAiHetzner\Enums\ApiMode;
use Mindtwo\LaravelAiHetzner\Prism\Hetzner as PrismHetzner;
use Prism\Prism\PrismManager;

class HetznerServiceProvider extends ServiceProvider
{
    public const DRIVER = 'hetzner';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ai-hetzner.php', 'ai-hetzner');

        $this->registerDefaultConnection();

        $this->app->singleton(
            HetznerManager::class,
            static fn (Application $app): HetznerManager => new HetznerManager($app->make('config')),
        );

        $this->callAfterResolving(AiManager::class, function (AiManager $manager): void {
            $manager->extend(self::DRIVER, fn (Application $app, array $config): HetznerProvider => new HetznerProvider(
                new HetznerGateway($app->make(Dispatcher::class)),
                $config,
                $app->make(Dispatcher::class),
            ));
        });

        $this->callAfterResolving(PrismManager::class, function (PrismManager $manager): void {
            $manager->extend(self::DRIVER, fn (Application $app, array $config): PrismHetzner => new PrismHetzner(
                apiKey: (string) ($config['api_key'] ?? ''),
                url: rtrim((string) ($config['url'] ?? 'https://inference.hetzner.com/v1'), '/'),
                apiMode: ApiMode::parse($config['api'] ?? ApiMode::Chat),
                anthropicVersion: (string) ($config['anthropic_version'] ?? '2023-06-01'),
                headers: array_filter($config['headers'] ?? [], filled(...)),
                defaultOptions: is_array($config['options'] ?? null) ? $config['options'] : [],
                attachments: AttachmentOptions::fromArray(is_array($config['attachments'] ?? null) ? $config['attachments'] : []),
                documents: $app->make(DocumentConverter::class),
                images: $app->make(ImageInliner::class),
            ));
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/ai-hetzner.php' => config_path('ai-hetzner.php'),
            ], 'ai-hetzner-config');

            $this->commands([
                HetznerStatusCommand::class,
            ]);
        }
    }

    /**
     * Register the default `ai.providers.hetzner` entry unless already defined by the host application.
     */
    protected function registerDefaultConnection(): void
    {
        $config = $this->app->make('config');

        if (! $config->has('ai.providers.'.self::DRIVER)) {
            $config->set('ai.providers.'.self::DRIVER, $config->get('ai-hetzner'));
        }
    }
}
