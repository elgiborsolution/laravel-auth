<?php

namespace ElgiborSolution\Authentication\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Namespaces the package's role/permission cache keys under a version token so
 * they can all be invalidated at once without flushing the application cache.
 */
class AuthCache
{
    public const VERSION_KEY = 'elgibor_auth:cache_version';

    public static function key(string $key): string
    {
        return 'elgibor_auth:'.Cache::rememberForever(self::VERSION_KEY, fn () => bin2hex(random_bytes(8))).':'.$key;
    }

    /** Orphans every key built by key(); old entries expire on their own TTL. */
    public static function invalidate(): void
    {
        Cache::forever(self::VERSION_KEY, bin2hex(random_bytes(8))); // not Str::uuid(): apps and tests may fake that sequence
    }
}
