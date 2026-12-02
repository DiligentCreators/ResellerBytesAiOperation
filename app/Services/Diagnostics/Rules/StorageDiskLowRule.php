<?php

namespace App\Services\Diagnostics\Rules;

use App\Models\WhmcsIntegration;

class StorageDiskLowRule extends AbstractIssueRule
{
    public function key(): string
    {
        return 'storage.disk_low';
    }

    public function detect(array $payload, WhmcsIntegration $integration): ?DetectedIssue
    {
        $host = $payload['host'] ?? null;
        if (! is_array($host) || ! is_numeric($host['disk_free_percent'] ?? null)) {
            return null;
        }

        $free = (float) $host['disk_free_percent'];
        $threshold = $this->floatSetting('monitoring.disk_free_warning_percent', 15.0);
        if ($free > $threshold) {
            return null;
        }

        $freeBytes = is_numeric($host['disk_free_bytes'] ?? null) ? (int) $host['disk_free_bytes'] : null;
        $totalBytes = $this->resolveTotalBytes($host, $freeBytes, $free);
        $scope = $this->normalizeScope($host['disk_scope'] ?? null);
        $minCriticalBytes = $this->intSetting(
            'monitoring.disk_free_min_bytes_critical',
            (int) config('monitoring.disk_free_min_bytes_critical', 21474836480),
        );
        $sharedMinTotal = (int) config('monitoring.disk_shared_volume_min_total_bytes', 2199023255552);

        $isSharedLike = $scope === 'shared_volume'
            || ($scope !== 'dedicated' && $totalBytes !== null && $totalBytes > $sharedMinTotal);

        $largeAbsoluteFree = $freeBytes !== null && $freeBytes >= $minCriticalBytes;

        $evidence = [
            'host.disk_free_percent' => $free,
            'monitoring.disk_free_warning_percent' => $threshold,
            'host.disk_free_bytes' => $freeBytes,
            'host.disk_total_bytes' => $totalBytes,
            'host.disk_scope' => $scope,
            'monitoring.disk_free_min_bytes_critical' => $minCriticalBytes,
        ];

        if ($isSharedLike) {
            if ($largeAbsoluteFree) {
                // Shared host volume still has ample absolute free space; customer cannot act.
                return null;
            }

            $evidence['assessment'] = 'shared_volume_host_disk';

            return new DetectedIssue(
                $this->key(),
                'warning',
                1,
                $evidence,
                summary: 'Free space percent is low on what looks like the host provider\'s shared multi-tenant volume, not your account quota. You usually cannot free or expand this disk yourself — contact your host if the shared volume is genuinely full.',
            );
        }

        if ($largeAbsoluteFree) {
            $evidence['assessment'] = 'large_absolute_free';

            return new DetectedIssue(
                $this->key(),
                'warning',
                1,
                $evidence,
                summary: 'Disk free percent is at or below the warning threshold, but absolute free space is still substantial. Treat this as an early capacity signal rather than an immediate outage risk.',
            );
        }

        return new DetectedIssue(
            $this->key(),
            $this->catalogSeverity($this->key()),
            1,
            $evidence,
        );
    }

    /**
     * @param  array<string, mixed>  $host
     */
    private function resolveTotalBytes(array $host, ?int $freeBytes, float $freePercent): ?int
    {
        if (is_numeric($host['disk_total_bytes'] ?? null)) {
            $total = (int) $host['disk_total_bytes'];

            return $total > 0 ? $total : null;
        }

        if ($freeBytes !== null && $freeBytes > 0 && $freePercent > 0.0 && $freePercent <= 100.0) {
            $estimated = (int) round($freeBytes / ($freePercent / 100.0));

            return $estimated > 0 ? $estimated : null;
        }

        return null;
    }

    private function normalizeScope(mixed $scope): string
    {
        if (! is_string($scope) || $scope === '') {
            return 'unknown';
        }

        return in_array($scope, ['shared_volume', 'dedicated', 'unknown'], true)
            ? $scope
            : 'unknown';
    }
}
