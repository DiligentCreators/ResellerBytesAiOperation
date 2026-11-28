<?php

use App\Models\TenantMembership;
use App\Models\User;
use App\Services\ProductTour\TourState;
use App\Services\Tenancy\TenantProvisioningService;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::registration());
    $this->skipUnlessFortifyHas(Features::emailVerification());
});

function tourOwnerFixture(): array
{
    $user = User::factory()->withTwoFactor()->create([
        'email_verified_at' => now(),
    ]);

    $tenant = app(TenantProvisioningService::class)->provisionOwnerWorkspace($user, [
        'name' => 'Tour Co',
        'country_code' => 'GB',
        'timezone' => 'UTC',
    ]);

    $tenant->forceFill(['onboarding_completed_at' => now()])->save();

    return [$user, $tenant];
}

it('requires authentication to mark the tour complete', function () {
    $this->post(route('tour.complete'))->assertRedirect();
});

it('shares tour props and auto-starts after onboarding when incomplete', function () {
    [$user] = tourOwnerFixture();

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('tour.completed', false)
            ->where('tour.should_auto_start', true)
            ->where('tour.variant', 'full')
            ->where('tour.completed_at', null));
});

it('marks the tour completed and is idempotent', function () {
    [$user] = tourOwnerFixture();

    $this->actingAs($user)
        ->from('/dashboard')
        ->post(route('tour.complete'))
        ->assertRedirect('/dashboard');

    expect($user->fresh()->tour_completed_at)->not->toBeNull();
    $firstCompletedAt = $user->fresh()->tour_completed_at;

    $this->actingAs($user)
        ->from('/dashboard')
        ->post(route('tour.complete'))
        ->assertRedirect('/dashboard');

    expect($user->fresh()->tour_completed_at?->eq($firstCompletedAt))->toBeTrue();

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('tour.completed', true)
            ->where('tour.should_auto_start', false)
            ->where('tour.completed_at', $firstCompletedAt->toIso8601String()));
});

it('uses the short tour variant for invited non-owner members', function () {
    [$owner, $tenant] = tourOwnerFixture();

    $member = User::factory()->withTwoFactor()->create([
        'email_verified_at' => now(),
    ]);

    $tenant->memberships()->create([
        'user_id' => $member->id,
        'role' => TenantMembership::ROLE_OPERATOR,
        'status' => TenantMembership::STATUS_ACTIVE,
        'invited_by_user_id' => $owner->id,
        'accepted_at' => now(),
    ]);

    expect(app(TourState::class)->variantFor($member))->toBe('short');

    $this->actingAs($member)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('tour.variant', 'short')
            ->where('tour.should_auto_start', true));
});
