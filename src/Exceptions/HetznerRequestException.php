<?php

namespace Mindtwo\LaravelAiHetzner\Exceptions;

use Illuminate\Http\Client\RequestException;
use Prism\Prism\Exceptions\PrismException;

class HetznerRequestException extends PrismException
{
    public function __construct(
        string $message,
        int $status,
        RequestException $previous,
        public readonly bool $consumptionCapExceeded = false,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $status, $previous);
    }
}
