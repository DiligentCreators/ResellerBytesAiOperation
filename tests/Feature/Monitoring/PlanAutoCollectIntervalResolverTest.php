<?php

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Models\WhmcsIntegration;
use App\Services\Monitoring\AutoCollectDueEvaluator;
use App\Services\Monitoring\PlanAutoCollectIntervalResolver;

it('derives plan intervals that keep a month of snapshots inside diagnostics_per_period', function (int $quota, int $expectedInterval) {
    $resolver = app(PlanAutoCollectIntervalResolver::class);

    expect($resolver->intervalMinutesForQuota($quota))->toBe($expectedInterval)
        ->and((int) floor(43200 / $expectedInterval))->toBeLessThanOrEqual($quota);
})->with([
    'starter 100' => [100, 432],
    'growth 500' => [500, 87],
    'business 2000' => [2000, 22],
    'enterprise 10000' => [10000, 5],
]);

it('paces tenant auto-collect slower than the platform five minute floor when the plan quota requires it', function () {
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $tenant = Tenant::create([
        'name' => 'Starter Pace Workspace',
        'slug' => 'starter-pace-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
        'created_by_user_id' => $owner->id,
    ]);
    $tenant->memberships()->create([
        'user_id' => $owner->id,
        'role' => TenantMembership::ROLE_OWNER,
        'status' => TenantMembership::STATUS_ACTIVE,
        'accepted_at' => now(),
    ]);

    TenantSubscription::create([
        'tenant_id' => $tenant->id,
        'plan_code' => 'starter',
        'billing_mode' => 'manual',
        'status' => 'active',
        'currency' => 'USD',
        'unit_amount_minor' => 0,
        'entitlements' => [
            'diagnostics.analysis' => true,
            'limits' => [
                'integrations' => 1,
                'members' => 3,
                'diagnostics_per_period' => 100,
            ],
        ],
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    $integration = WhmcsIntegration::create([
        'tenant_id' => $tenant->id,
        'owner_user_id' => $owner->id,
        'name' => 'Starter install',
        'status' => 'active',
        'secret' => bin2hex(random_bytes(32)),
        'secret_version' => 1,
        'auto_collect_enabled' => true,
        'last_auto_collect_at' => now('UTC')->subMinutes(10),
        'heartbeat_state' => WhmcsIntegration::HEARTBEAT_STATE_UNKNOWN,
    ]);

    config([
        'monitoring.auto_collect_interval_minutes' => 5,
        'monitoring.max_snapshots_per_install_per_day' => 288,
        'monitoring.auto_collect_quota_month_minutes' => 43200,
    ]);

    $resolver = app(PlanAutoCollectIntervalResolver::class);
    $paced = $resolver->forIntegration($integration, 5, 288);

    expect($paced['interval_minutes'])->toBe(432)
        ->and($paced['max_per_day'])->toBe(3)
        ->and(app(AutoCollectDueEvaluator::class)->isDue($integration))->toBeFalse();

    $integration->forceFill(['last_auto_collect_at' => now('UTC')->subMinutes(432)])->save();
    expect(app(AutoCollectDueEvaluator::class)->isDue($integration->fresh()))->toBeTrue();
});

it('keeps the platform five minute cadence for enterprise-scale diagnostics quotas', function () {
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $tenant = Tenant::create([
        'name' => 'Enterprise Pace Workspace',
        'slug' => 'enterprise-pace-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
        'created_by_user_id' => $owner->id,
    ]);
    $tenant->memberships()->create([
        'user_id' => $owner->id,
        'role' => TenantMembership::ROLE_OWNER,
        'status' => TenantMembership::STATUS_ACTIVE,
        'accepted_at' => now(),
    ]);

    TenantSubscription::create([
        'tenant_id' => $tenant->id,
        'plan_code' => 'enterprise',
        'billing_mode' => 'manual',
        'status' => 'active',
        'currency' => 'USD',
        'unit_amount_minor' => 0,
        'entitlements' => [
            'diagnostics.analysis' => true,
            'limits' => [
                'integrations' => 50,
                'members' => 100,
                'diagnostics_per_period' => 10000,
            ],
        ],
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    $integration = WhmcsIntegration::create([
        'tenant_id' => $tenant->id,
        'owner_user_id' => $owner->id,
        'name' => 'Enterprise install',
        'status' => 'active',
        'secret' => bin2hex(random_bytes(32)),
        'secret_version' => 1,
        'auto_collect_enabled' => true,
        'last_auto_collect_at' => now('UTC')->subMinutes(5),
        'heartbeat_state' => WhmcsIntegration::HEARTBEAT_STATE_UNKNOWN,
    ]);

    config([
        'monitoring.auto_collect_interval_minutes' => 5,
        'monitoring.max_snapshots_per_install_per_day' => 288,
        'monitoring.auto_collect_quota_month_minutes' => 43200,
    ]);

    $paced = app(PlanAutoCollectIntervalResolver::class)->forIntegration($integration, 5, 288);

    expect($paced['interval_minutes'])->toBe(5)
        ->and($paced['max_per_day'])->toBe(288)
        ->and(app(AutoCollectDueEvaluator::class)->isDue($integration))->toBeTrue();
});
