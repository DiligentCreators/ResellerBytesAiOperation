<?php

use App\Http\Middleware\EnsureEmailIsVerified;
use App\Models\Plan;
use App\Models\TenantMembership;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\Tenancy\TenantProvisioningService;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::emailVerification());
});

function unverifiedOwnerWithWorkspace(): array
{
    $user = User::factory()->unverified()->create([
        'two_factor_secret' => null,
        'two_factor_confirmed_at' => null,
    ]);

    $tenant = app(TenantProvisioningService::class)->provisionOwnerWorkspace($user, [
        'name' => 'Unverified Gates Co',
        'country_code' => 'US',
        'timezone' => 'UTC',
    ]);

    TenantSubscription::create([
        'tenant_id' => $tenant->id,
        'plan_code' => 'unverified-gates-plan',
        'billing_mode' => 'manual',
        'status' => 'active',
        'currency' => 'USD',
        'unit_amount_minor' => 0,
        'entitlements' => ['limits' => ['integrations' => 5, 'members' => 10]],
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    return [$user, $tenant];
}

test('unverified users cannot create integrations and see a clear verification message', function () {
    [$user, $tenant] = unverifiedOwnerWithWorkspace();

    $this->actingAs($user)
        ->from(route('verification.notice'))
        ->post('/integrations', [
            'name' => 'Blocked Integration',
            'tenant_id' => $tenant->id,
        ])
        ->assertRedirect(route('verification.notice'))
        ->assertSessionHas('status', 'Verify your email before creating a WHMCS integration.');
});

test('unverified users cannot invite members and see a clear verification message', function () {
    [$user, $tenant] = unverifiedOwnerWithWorkspace();

    $this->actingAs($user)
        ->post(route('tenants.memberships.invite', $tenant), [
            'email' => 'teammate@example.test',
            'role' => TenantMembership::ROLE_VIEWER,
        ])
        ->assertRedirect(route('verification.notice'))
        ->assertSessionHas('status', 'Verify your email before inviting workspace members.');
});

test('unverified users cannot download the addon and see a clear verification message', function () {
    [$user] = unverifiedOwnerWithWorkspace();

    $this->actingAs($user)
        ->get('/whmcs-addon/download')
        ->assertRedirect(route('verification.notice'))
        ->assertSessionHas('status', 'Verify your email before downloading the WHMCS addon.');
});

test('unverified users cannot start checkout and see a clear verification message', function () {
    [$user, $tenant] = unverifiedOwnerWithWorkspace();

    $plan = Plan::factory()->create([
        'code' => 'unverified-checkout-'.uniqid(),
        'monthly_active' => true,
        'is_public' => true,
    ]);

    $this->actingAs($user)
        ->post(route('billing.checkout.store', ['tenant' => $tenant, 'plan' => $plan]), [
            'charge_period' => 'monthly',
        ])
        ->assertRedirect(route('verification.notice'))
        ->assertSessionHas('status', 'Verify your email before starting checkout or a trial.');
});

test('verification notice explains gated actions by default', function () {
    [$user] = unverifiedOwnerWithWorkspace();

    $this->actingAs($user)
        ->get(route('verification.notice'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('auth/verify-email')
            ->where('verificationRequiredMessage', null));

    expect(EnsureEmailIsVerified::DEFAULT_MESSAGE)->toContain('creating integrations');
});
