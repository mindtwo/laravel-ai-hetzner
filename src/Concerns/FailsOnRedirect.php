<?php

namespace Mindtwo\LaravelAiHetzner\Concerns;

use Prism\Prism\Exceptions\PrismException;
use Psr\Http\Message\ResponseInterface;

trait FailsOnRedirect
{
    /**
     * Guard against unexpected HTTP 3xx redirects (e.g. misconfigured proxies or SSO gates).
     */
    protected function failOnRedirect(ResponseInterface $response): ResponseInterface
    {
        $status = $response->getStatusCode();

        if ($status >= 300 && $status < 400) {
            throw PrismException::providerResponseError(sprintf(
                'Hetzner Inference API request was unexpectedly redirected (%d to %s). Verify your HETZNER_AI_URL and proxy configuration.',
                $status,
                $response->getHeaderLine('Location') ?: 'unknown location',
            ));
        }

        return $response;
    }
}
