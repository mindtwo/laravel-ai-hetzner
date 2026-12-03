<?php

namespace Mindtwo\LaravelAiHetzner\Facades;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Facade;
use Mindtwo\LaravelAiHetzner\Client\HetznerClient;
use Mindtwo\LaravelAiHetzner\Client\HetznerManager;
use Mindtwo\LaravelAiHetzner\Client\ModelInfo;
use Mindtwo\LaravelAiHetzner\Client\TokenCount;
use Mindtwo\LaravelAiHetzner\Enums\ApiMode;
use Mindtwo\LaravelAiHetzner\Enums\HetznerModel;

/**
 * @method static HetznerClient connection(?string $name = null)
 * @method static void purge(?string $name = null)
 * @method static bool health()
 * @method static Collection<int, ModelInfo> models()
 * @method static Collection<int, ModelInfo> uniqueModels()
 * @method static bool hasModel(HetznerModel|string $model)
 * @method static string model()
 * @method static ApiMode apiMode()
 * @method static int contextWindow(HetznerModel|string|null $model = null)
 * @method static TokenCount countTokens(string|array $input, ?string $instructions = null, HetznerModel|string|null $model = null, array $options = [])
 * @method static bool fits(string|array $input, int $reserve = 0, ?string $instructions = null, HetznerModel|string|null $model = null, array $options = [])
 * @method static string resolveModel(HetznerModel|string $model)
 *
 * @see HetznerManager
 * @see HetznerClient
 */
class Hetzner extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return HetznerManager::class;
    }
}
