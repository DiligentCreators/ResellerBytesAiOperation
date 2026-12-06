<?php

namespace App\Services\Alerts;

use App\Events\CriticalFindingRaised;
use App\Models\DiagnosticFinding;
use Illuminate\Database\Eloquent\Builder;

/**
 * Decides whether a newly persisted critical finding should raise a workspace alert.
 */
final class CriticalFindingAlertGate
{
    public function maybeRaise(DiagnosticFinding $finding): void
    {
        if ($finding->severity !== 'critical' || $finding->tenant_id === null) {
            return;
        }

        if (! $this->isNewOrWorsened($finding)) {
            return;
        }

        event(new CriticalFindingRaised($finding->id, $finding->tenant_id));
    }

    private function isNewOrWorsened(DiagnosticFinding $finding): bool
    {
        $finding->loadMissing('diagnosticRun');
        $integrationId = $finding->diagnosticRun?->integration_id;
        if ($integrationId === null) {
            return true;
        }

        $prior = DiagnosticFinding::query()
            ->where('fingerprint', $finding->fingerprint)
            ->whereKeyNot($finding->id)
            ->whereHas('diagnosticRun', function (Builder $query) use ($integrationId): void {
                $query->where('integration_id', $integrationId);
            })
            ->latest('created_at')
            ->first();

        if ($prior === null) {
            return true;
        }

        // Continuing critical issue rolled forward onto a newer finding row after supersede.
        if ($prior->severity === 'critical' && $prior->merged_into_finding_id === $finding->id) {
            return false;
        }

        // Still-open prior critical copy (gate called before supersede, or race).
        if ($prior->isActive() && $prior->severity === 'critical') {
            return false;
        }

        // Truly closed critical that reappears should alert again.
        if ($prior->severity === 'critical' && ! $prior->isActive() && $prior->merged_into_finding_id === null) {
            return true;
        }

        return $prior->severity !== 'critical';
    }
}
