<?php

namespace App\Services\ProductTour;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Carbon;

class TourState
{
    /**
     * Shared Inertia payload for the first-run product tour.
     *
     * @return array{
     *     completed: bool,
     *     completed_at: string|null,
     *     should_auto_start: bool,
     *     variant: 'full'|'short'
     * }
     */
    public function forUser(?User $user): array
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
        $variant = $this->variantFor($user);
        $workspaceReady = $this->hasCompletedOnboardingWorkspace($user);

        return [
            'completed' => $completed,
            'completed_at' => $completedAt?->toIso8601String(),
            'should_auto_start' => ! $completed && $workspaceReady,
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
        $roles = $user->tenantMemberships()
            ->where('status', TenantMembership::STATUS_ACTIVE)
            ->whereHas('tenant', fn ($query) => $query->where('status', Tenant::STATUS_ACTIVE))
            ->pluck('role');

        if ($roles->contains(TenantMembership::ROLE_OWNER) || $roles->contains(TenantMembership::ROLE_ADMIN)) {
            return 'full';
        }

        return 'short';
    }

    private function hasCompletedOnboardingWorkspace(User $user): bool
    {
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
}
