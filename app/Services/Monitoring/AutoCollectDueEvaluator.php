<?php

namespace App\Services\Monitoring;

use App\Models\DiagnosticRun;
use App\Models\WhmcsIntegration;
use App\Services\PlatformSettings;
use App\Services\Tenancy\TenantResourceLimitService;
use Illuminate\Support\Carbon;

class AutoCollectDueEvaluator
{
    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly TenantResourceLimitService $resourceLimits,
        private readonly PlanAutoCollectIntervalResolver $planIntervals,
    ) {}

    public function isDue(WhmcsIntegration $integration): bool
    {
        if (! (bool) $integration->getAttribute('auto_collect_enabled')) {
            return false;
        }

        $platformInterval = $this->intSetting('monitoring.auto_collect_interval_minutes', 5);
        $platformMaxPerDay = $this->intSetting('monitoring.max_snapshots_per_install_per_day', 288);
        $paced = $this->planIntervals->forIntegration($integration, $platformInterval, $platformMaxPerDay);
        $intervalMinutes = $paced['interval_minutes'];
        $maxPerDay = $paced['max_per_day'];

        $lastAutoCollect = $integration->getAttribute('last_auto_collect_at');
        if ($lastAutoCollect !== null) {
            try {
                $last = Carbon::parse($lastAutoCollect)->utc();
            } catch (\Throwable) {
                $last = null;
            }

            if ($last !== null && $last->greaterThan(now('UTC')->subMinutes($intervalMinutes))) {
                return false;
            }
        }

        $dayStart = now('UTC')->startOfDay();
        $todayCount = DiagnosticRun::query()
            ->where('integration_id', $integration->id)
            ->where('received_at', '>=', $dayStart)
            ->count();

        if ($todayCount >= $maxPerDay) {
            return false;
        }

        $tenantId = $integration->tenant_id;
        if (is_string($tenantId) && $tenantId !== '') {
            if (! $this->resourceLimits->hasDiagnosticCapacity($tenantId)) {
                return false;
            }
        }

        return true;
    }

    private function intSetting(string $key, int $default): int
    {
        try {
            $value = $this->settings->get($key);
        } catch (\Throwable) {
            $value = config($key, $default);
        }

        return is_numeric($value) ? max(1, (int) $value) : $default;
    }
}
