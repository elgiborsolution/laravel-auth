<?php

namespace ElgiborSolution\Authentication\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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

    /**
     * invalidate() now and again after the open transaction commits (at once without one), so a request that
     * caches between the write and the commit cannot keep the old state.
     */
    public static function invalidateNowAndAfterCommit(): void
    {
        self::invalidate();
        DB::afterCommit(fn () => self::invalidate());
    }

    /** Orphans every key built by key(); old entries expire on their own TTL. */
    public static function invalidate(): void
    {
        Cache::forever(self::VERSION_KEY, bin2hex(random_bytes(8))); // not Str::uuid(): apps and tests may fake that sequence
    }
}
