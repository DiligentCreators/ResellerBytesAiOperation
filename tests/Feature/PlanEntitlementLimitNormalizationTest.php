<?php

use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\Tenancy\TenantEntitlementService;
use App\Support\Billing\EntitlementNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('normalizes string entitlement limits on plan read', function () {
    $plan = Plan::factory()->create([
        'entitlements' => [
            'limits' => [
                'members' => 5,
                'integrations' => 2,
            ],
        ],
    ]);

    DB::table('plans')->where('id', $plan->id)->update([
        'entitlements' => json_encode([
            'safe_actions.enabled' => true,
            'limits' => [
                'members' => '10',
                'integrations' => '3',
                'diagnostics_per_period' => '500',
            ],
        ], JSON_THROW_ON_ERROR),
    ]);

    $fresh = $plan->fresh();
    $limits = $fresh->entitlements['limits'];

    expect($limits['members'])->toBe(10)
        ->and($limits['integrations'])->toBe(3)
        ->and($limits['diagnostics_per_period'])->toBe(500)
        ->and($limits['members'])->toBeInt();
});

it('normalizes string limits on subscription snapshots at read time', function () {
    $tenant = Tenant::create([
        'name' => 'Limit Cast Tenant',
        'slug' => 'limit-cast-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);
    $user = User::factory()->create();
    $tenant->memberships()->create([
        'user_id' => $user->id,
        'role' => TenantMembership::ROLE_OWNER,
        'status' => TenantMembership::STATUS_ACTIVE,
        'accepted_at' => now(),
    ]);

    // Insert raw string limits (legacy JSON). Snapshot UPDATE triggers forbid later edits.
    $subscriptionId = DB::table('tenant_subscriptions')->insertGetId([
        'tenant_id' => $tenant->id,
        'plan_code' => 'starter',
        'billing_mode' => 'automated',
        'status' => 'active',
        'currency' => 'USD',
        'unit_amount_minor' => 1000,
        'charge_period' => 'monthly',
        'entitlements' => json_encode(['limits' => ['integrations' => '3']], JSON_THROW_ON_ERROR),
        'cancel_at_period_end' => false,
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
        'created_by_user_id' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(app(TenantEntitlementService::class)->requireLimit($tenant->id, 'integrations', 3)->id)
        ->toBe($subscriptionId);
});

it('migration normalizes stored plan limit strings without changing prices', function () {
    $plan = Plan::factory()->create([
        'price_monthly_minor' => 2500,
        'price_yearly_minor' => 25000,
        'entitlements' => ['limits' => ['members' => 1]],
    ]);

    DB::table('plans')->where('id', $plan->id)->update([
        'entitlements' => json_encode([
            'limits' => ['members' => '10', 'integrations' => '3'],
        ], JSON_THROW_ON_ERROR),
    ]);

    $migration = require database_path('migrations/2026_12_02_030000_normalize_plan_entitlement_limit_types.php');
    $migration->up();

    $row = DB::table('plans')->where('id', $plan->id)->first();
    $decoded = json_decode((string) $row->entitlements, true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['limits']['members'])->toBe(10)
        ->and($decoded['limits']['integrations'])->toBe(3)
        ->and((int) $row->price_monthly_minor)->toBe(2500)
        ->and((int) $row->price_yearly_minor)->toBe(25000)
        ->and(EntitlementNormalizer::needsNormalization($decoded))->toBeFalse();
});
