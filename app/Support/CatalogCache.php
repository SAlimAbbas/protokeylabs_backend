<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

class CatalogCache
{
    public const VERSION_KEY = 'catalog_cache_version';

    public static function version(): int
    {
        return (int) Cache::rememberForever(self::VERSION_KEY, fn () => 1);
    }

    public static function bump(): int
    {
        $next = self::version() + 1;
        Cache::forever(self::VERSION_KEY, $next);

        return $next;
    }

    public static function key(string $name, string $suffix = ''): string
    {
        $v = self::version();
        return $suffix !== '' ? "catalog:v{$v}:{$name}:{$suffix}" : "catalog:v{$v}:{$name}";
    }
}
