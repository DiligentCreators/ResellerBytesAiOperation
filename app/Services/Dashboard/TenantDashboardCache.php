<?php

namespace App\Services\Dashboard;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Short-lived, tenant-scoped cache for expensive Home dashboard aggregates.
 */
class TenantDashboardCache
{
    public const TTL_SECONDS = 45;

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @return TValue
     */
    public function remember(string $tenantId, string $key, Closure $callback, int $ttlSeconds = self::TTL_SECONDS): mixed
    {
        return Cache::remember($this->cacheKey($tenantId, $key), $ttlSeconds, $callback);
    }

    public function forget(string $tenantId, string $key): void
    {
        Cache::forget($this->cacheKey($tenantId, $key));
    }

    public function flushTenant(string $tenantId): void
    {
        foreach (['health_card', 'recovered_month'] as $key) {
            $this->forget($tenantId, $key);
        }
    }

    public function cacheKey(string $tenantId, string $key): string
    {
        return "rb:tenant:{$tenantId}:dashboard:{$key}";
    }
}
