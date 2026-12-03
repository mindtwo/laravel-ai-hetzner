<?php

namespace Mindtwo\LaravelAiHetzner;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\AiManager;
use Mindtwo\LaravelAiHetzner\Attachments\AttachmentOptions;
use Mindtwo\LaravelAiHetzner\Attachments\DocumentConverter;
use Mindtwo\LaravelAiHetzner\Attachments\ImageInliner;
use Mindtwo\LaravelAiHetzner\Attachments\Renderers\RendererResolver;
use Mindtwo\LaravelAiHetzner\Client\HetznerManager;
use Mindtwo\LaravelAiHetzner\Console\HetznerStatusCommand;
use Mindtwo\LaravelAiHetzner\Enums\ApiMode;
use Mindtwo\LaravelAiHetzner\Prism\Hetzner as PrismHetzner;
use Mindtwo\LaravelAiHetzner\Support\ConnectionConfig;
use Prism\Prism\PrismManager;

class HetznerServiceProvider extends ServiceProvider
{
    public const DRIVER = 'hetzner';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ai-hetzner.php', 'ai-hetzner');

        $this->app->singleton(RendererResolver::class);

        $this->app->singleton(
            HetznerManager::class,
            static fn (Application $app): HetznerManager => new HetznerManager($app->make('config')),
        );

        $this->callAfterResolving(AiManager::class, function (AiManager $manager): void {
            $manager->extend(self::DRIVER, fn (Application $app, array $config): HetznerProvider => new HetznerProvider(
                new HetznerGateway,
                ConnectionConfig::resolve($config, (array) $app->make('config')->get('ai-hetzner')),
                $app->make(Dispatcher::class),
            ));
        });

        $this->callAfterResolving(PrismManager::class, function (PrismManager $manager): void {
            $manager->extend(self::DRIVER, function (Application $app, array $config): PrismHetzner {
                $defaults = (array) $app->make('config')->get('ai-hetzner');

                // Only an unconfigured standalone Prism call falls back to the main connection.
                // SDK requests always carry api_key, including an empty key for missing credentials.
                if (! array_key_exists('api_key', $config) && ! array_key_exists('key', $config)) {
                    $defaults = array_replace_recursive($defaults, (array) $app->make('config')->get('ai.providers.hetzner', []));
                }

                $config = array_replace_recursive($defaults, $config);

                return new PrismHetzner(
                    apiKey: (string) ($config['api_key'] ?? $config['key'] ?? ''),
                    url: ConnectionConfig::baseUrl((string) ($config['url'] ?? 'https://inference.hetzner.com/v1')),
                    apiMode: ApiMode::parse($config['api'] ?? ApiMode::Chat),
                    anthropicVersion: (string) ($config['anthropic_version'] ?? '2023-06-01'),
                    headers: array_filter($config['headers'] ?? [], filled(...)),
                    defaultOptions: is_array($config['options'] ?? null) ? $config['options'] : [],
                    attachments: AttachmentOptions::fromArray(is_array($config['attachments'] ?? null) ? $config['attachments'] : []),
                    documents: $app->make(DocumentConverter::class),
                    images: $app->make(ImageInliner::class),
                    timeout: max(1, (int) ($config['timeout'] ?? 120)),
                );
            });
        });
    }

    public function boot(): void
    {
        $this->registerDefaultConnection();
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
