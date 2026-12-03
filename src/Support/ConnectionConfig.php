<?php

namespace Mindtwo\LaravelAiHetzner\Support;

use Illuminate\Support\Arr;

class ConnectionConfig
{
    public static function resolve(array $config, array $defaults): array
    {
        return array_replace_recursive(Arr::except($defaults, ['key']), $config);
    }

    public static function baseUrl(string $url): string
    {
        $url = rtrim(trim($url), '/') ?: 'https://inference.hetzner.com/v1';

        return (parse_url($url, PHP_URL_PATH) ?: '') === '' ? $url.'/v1' : $url;
    }
}
