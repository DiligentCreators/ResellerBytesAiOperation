<?php

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Dashboard\TenantDashboardCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

it('remembers and forgets tenant-scoped dashboard cache keys', function () {
    Cache::flush();

    $cache = app(TenantDashboardCache::class);
    $tenantId = (string) Str::uuid();
    $calls = 0;

    $first = $cache->remember($tenantId, 'health_card', function () use (&$calls): array {
        $calls++;

        return ['score' => 42];
    });

    $second = $cache->remember($tenantId, 'health_card', function () use (&$calls): array {
        $calls++;

        return ['score' => 99];
    });

    expect($first)->toBe(['score' => 42])
        ->and($second)->toBe(['score' => 42])
        ->and($calls)->toBe(1);

    $cache->flushTenant($tenantId);

    $third = $cache->remember($tenantId, 'health_card', function () use (&$calls): array {
        $calls++;

        return ['score' => 7];
    });

    expect($third)->toBe(['score' => 7])
        ->and($calls)->toBe(2);
});

it('flushes dashboard cache when a finding workflow changes', function () {
    Cache::flush();

    $owner = User::factory()->withTwoFactor()->create(['email_verified_at' => now()]);
    $tenant = Tenant::create([
        'name' => 'Cache Flush Workspace',
        'slug' => 'cache-flush-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
        'created_by_user_id' => $owner->id,
    ]);
    $tenant->memberships()->create([
        'user_id' => $owner->id,
        'role' => TenantMembership::ROLE_OWNER,
        'status' => TenantMembership::STATUS_ACTIVE,
        'accepted_at' => now(),
    ]);

    $cache = app(TenantDashboardCache::class);
    $cache->remember((string) $tenant->id, 'health_card', fn (): array => ['score' => 11]);
    $cache->remember((string) $tenant->id, 'recovered_month', fn (): array => ['amount' => 1.0, 'display' => '1.00']);

    expect(Cache::has($cache->cacheKey((string) $tenant->id, 'health_card')))->toBeTrue();

    $cache->flushTenant((string) $tenant->id);

    expect(Cache::has($cache->cacheKey((string) $tenant->id, 'health_card')))->toBeFalse()
        ->and(Cache::has($cache->cacheKey((string) $tenant->id, 'recovered_month')))->toBeFalse();
});
