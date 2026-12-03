<?php

namespace Mindtwo\LaravelAiHetzner\Exceptions;

use Laravel\Ai\Exceptions\RateLimitedException;
use Throwable;

class HetznerRateLimitedException extends RateLimitedException
{
    public function __construct(string $message, int $code, Throwable $previous, public readonly ?int $retryAfter)
    {
        parent::__construct($message, $code, $previous);
    }
}
