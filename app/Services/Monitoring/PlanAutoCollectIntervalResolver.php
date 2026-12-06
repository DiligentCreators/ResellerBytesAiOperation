<?php

namespace App\Services\Monitoring;

use App\Models\TenantSubscription;
use App\Models\WhmcsIntegration;
use App\Services\Tenancy\TenantEntitlementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Paces auto-collect so a full reference month of snapshots fits inside the
 * tenant's diagnostics_per_period entitlement. The platform interval / daily
 * cap remain the floor for cadence (never faster than configured).
 */
class PlanAutoCollectIntervalResolver
{
    public function __construct(
        private readonly TenantEntitlementService $entitlements,
    ) {}

    /**
     * @return array{interval_minutes: int, max_per_day: int}
     */
    public function forIntegration(
        WhmcsIntegration $integration,
        int $platformIntervalMinutes,
        int $platformMaxPerDay,
    ): array {
        $interval = max(1, $platformIntervalMinutes);
        $maxPerDay = max(1, $platformMaxPerDay);

        $tenantId = $integration->tenant_id;
        if (! is_string($tenantId) || $tenantId === '') {
            return [
                'interval_minutes' => $interval,
                'max_per_day' => $maxPerDay,
            ];
        }

        try {
            $subscription = $this->entitlements->activeSubscription($tenantId);
        } catch (AuthorizationException|ModelNotFoundException) {
            return [
                'interval_minutes' => $interval,
                'max_per_day' => $maxPerDay,
            ];
        }

        $quota = $this->diagnosticsQuota($subscription);
        if ($quota !== null) {
            $interval = max($interval, $this->intervalMinutesForQuota($quota));
        }

        $quotaDailyCap = max(1, intdiv(24 * 60, $interval));

        return [
            'interval_minutes' => $interval,
            'max_per_day' => min($maxPerDay, $quotaDailyCap),
        ];
    }

    /**
     * Minimum minutes between auto-collects so ceil(month_minutes / interval)
     * stays within the period diagnostics allowance (single-install assumption).
     */
    public function intervalMinutesForQuota(int $diagnosticsPerPeriod): int
    {
        $monthMinutes = max(1, (int) config('monitoring.auto_collect_quota_month_minutes', 30 * 24 * 60));
        $quota = max(1, $diagnosticsPerPeriod);

        return (int) max(1, (int) ceil($monthMinutes / $quota));
    }

    private function diagnosticsQuota(TenantSubscription $subscription): ?int
    {
        $entitlements = (array) $subscription->entitlements;
        $limits = $entitlements['limits'] ?? [];
        $value = is_array($limits) ? ($limits['diagnostics_per_period'] ?? null) : null;

        if (! is_int($value) || $value <= 0) {
            return null;
        }

        return $value;
    }
}
