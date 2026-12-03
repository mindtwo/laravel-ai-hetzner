<?php

namespace Mindtwo\LaravelAiHetzner\Client;

use Illuminate\Contracts\Config\Repository;
use Mindtwo\LaravelAiHetzner\Exceptions\HetznerApiException;
use Mindtwo\LaravelAiHetzner\HetznerServiceProvider;
use Mindtwo\LaravelAiHetzner\Support\ConnectionConfig;

/**
 * Resolves HetznerClient instances per configured `ai.providers.*` connection.
 *
 * @mixin HetznerClient
 */
class HetznerManager
{
    /**
     * @var array<string, HetznerClient>
     */
    protected array $clients = [];

    public function __construct(
        protected Repository $config,
    ) {}

    public function connection(?string $name = null): HetznerClient
    {
        $name ??= HetznerServiceProvider::DRIVER;

        $config = $this->config->get('ai.providers.'.$name);

        if (! is_array($config) || ($config['driver'] ?? null) !== HetznerServiceProvider::DRIVER) {
            throw HetznerApiException::unknownConnection($name);
        }

        return $this->clients[$name] ??= new HetznerClient($name, ConnectionConfig::resolve($config, (array) $this->config->get('ai-hetzner')));
    }

    /**
     * Flush cached client instances (useful when configuration changes at runtime or in tests).
     */
    public function purge(?string $name = null): void
    {
        if ($name === null) {
            $this->clients = [];

            return;
        }

        unset($this->clients[$name]);
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->connection()->{$method}(...$arguments);
    }
}
