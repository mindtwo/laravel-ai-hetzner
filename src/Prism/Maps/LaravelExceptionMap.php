<?php

namespace Mindtwo\LaravelAiHetzner\Prism\Maps;

use Laravel\Ai\Contracts\Providers\Provider;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Mindtwo\LaravelAiHetzner\Exceptions\HetznerRateLimitedException;
use Mindtwo\LaravelAiHetzner\Exceptions\HetznerRequestException;
use Prism\Prism\Exceptions\PrismException;

class LaravelExceptionMap
{
    public static function toAiException(PrismException $e, Provider $provider, string $model): AiException
    {
        if ($e instanceof HetznerRequestException) {
            if ($e->consumptionCapExceeded) {
                return new InsufficientCreditsException($e->getMessage(), $e->getCode(), $e);
            }

            return match ($e->getCode()) {
                429 => new HetznerRateLimitedException($e->getMessage(), 429, $e, $e->retryAfter),
                502, 503, 504, 529 => new ProviderOverloadedException($e->getMessage(), $e->getCode(), $e),
                default => new AiException($e->getMessage(), $e->getCode(), $e),
            };
        }

        return new AiException($e->getMessage(), $e->getCode(), $e);
    }
}
