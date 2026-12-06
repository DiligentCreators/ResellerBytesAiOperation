<?php

namespace App\Services\ProductTour;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TourState
{
    /**
     * Shared Inertia payload for the first-run product tour.
     *
     * @param  Collection<int, TenantMembership>|null  $memberships  Optional preloaded active memberships.
     * @return array{
     *     completed: bool,
     *     completed_at: string|null,
     *     should_auto_start: bool,
     *     variant: 'full'|'short'
     * }
     */
    public function forUser(?User $user, ?Collection $memberships = null): array
    {
        if ($user === null) {
            return [
                'completed' => false,
                'completed_at' => null,
                'should_auto_start' => false,
                'variant' => 'full',
            ];
        }

        $completedAt = $user->tour_completed_at;
        $completed = $completedAt !== null;
        $activeMemberships = $memberships ?? $this->activeMemberships($user);
        $variant = $this->variantFromMemberships($activeMemberships);

        // Completed tours never auto-start; skip the onboarding workspace lookup.
        $shouldAutoStart = ! $completed && $this->hasCompletedOnboardingWorkspace($activeMemberships, $user);

        return [
            'completed' => $completed,
            'completed_at' => $completedAt?->toIso8601String(),
            'should_auto_start' => $shouldAutoStart,
            'variant' => $variant,
        ];
    }

    public function markCompleted(User $user): void
    {
        if ($user->tour_completed_at !== null) {
            return;
        }

        $user->forceFill(['tour_completed_at' => Carbon::now()])->save();
    }

    /**
     * @return 'full'|'short'
     */
    public function variantFor(User $user): string
    {
        return $this->variantFromMemberships($this->activeMemberships($user));
    }

    /**
     * @param  Collection<int, TenantMembership>  $memberships
     * @return 'full'|'short'
     */
    private function variantFromMemberships(Collection $memberships): string
    {
        $roles = $memberships->pluck('role');

        if ($roles->contains(TenantMembership::ROLE_OWNER) || $roles->contains(TenantMembership::ROLE_ADMIN)) {
            return 'full';
        }

        return 'short';
    }

    /**
     * @param  Collection<int, TenantMembership>  $memberships
     */
    private function hasCompletedOnboardingWorkspace(Collection $memberships, User $user): bool
    {
        if ($memberships->isNotEmpty() && $memberships->every(
            fn (TenantMembership $membership): bool => $membership->relationLoaded('tenant')
        )) {
            return $memberships->contains(
                function (TenantMembership $membership): bool {
                    $tenant = $membership->tenant;

                    return $tenant instanceof Tenant
                        && $tenant->status === Tenant::STATUS_ACTIVE
                        && $tenant->onboarding_completed_at !== null;
                }
            );
        }

        return $user->tenantMemberships()
            ->where('status', TenantMembership::STATUS_ACTIVE)
            ->whereHas(
                'tenant',
                fn ($query) => $query
                    ->where('status', Tenant::STATUS_ACTIVE)
                    ->whereNotNull('onboarding_completed_at')
            )
            ->exists();
    }

    /**
     * @return Collection<int, TenantMembership>
     */
    private function activeMemberships(User $user): Collection
    {
        return $user->tenantMemberships()
            ->where('status', TenantMembership::STATUS_ACTIVE)
            ->whereHas('tenant', fn ($query) => $query->where('status', Tenant::STATUS_ACTIVE))
            ->with(['tenant:id,name,slug,status,timezone,onboarding_completed_at'])
            ->orderBy('created_at')
            ->get();
    }
}
