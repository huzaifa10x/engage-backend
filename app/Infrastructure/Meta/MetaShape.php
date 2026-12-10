<?php

declare(strict_types=1);

namespace App\Infrastructure\Meta;

use Illuminate\Support\Arr;

/**
 * Reads Meta payloads by the names in config/meta_identity.php: the first present key wins.
 * Keys may use dots for nested values ("data.0.username_suggestions").
 */
final class MetaShape
{
    public static function config(string $key): mixed
    {
        return config('meta_identity.'.$key);
    }

    /** @param  array<mixed>  $payload */
    public static function first(array $payload, string $keysConfig): mixed
    {
        foreach ((array) self::config($keysConfig) as $key) {
            $value = Arr::get($payload, (string) $key);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /** @param  array<mixed>  $payload */
    public static function string(array $payload, string $keysConfig): ?string
    {
        $v = self::first($payload, $keysConfig);

        return is_scalar($v) && (string) $v !== '' ? (string) $v : null;
    }

    public static function path(string $pathConfig, string $id): string
    {
        return str_replace('{id}', $id, (string) self::config($pathConfig));
    }
}
