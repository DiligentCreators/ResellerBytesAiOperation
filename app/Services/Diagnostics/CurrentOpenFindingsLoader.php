<?php

namespace App\Services\Diagnostics;

use App\Models\DiagnosticFinding;
use App\Models\User;
use App\Services\Tenancy\TenantRecordQuery;
use Illuminate\Support\Collection;

/**
 * Request-scoped loader for active current-issue findings shared by Home presenters.
 */
class CurrentOpenFindingsLoader
{
    /** @var array<int|string, Collection<int, DiagnosticFinding>> */
    private array $openByUser = [];

    public function __construct(
        private readonly TenantRecordQuery $tenantRecords,
    ) {}

    /**
     * @return Collection<int, DiagnosticFinding>
     */
    public function openForUser(?User $user): Collection
    {
        if ($user === null) {
            return collect();
        }

        $key = (string) $user->getKey();
        if (array_key_exists($key, $this->openByUser)) {
            return $this->openByUser[$key];
        }

        return $this->openByUser[$key] = $this->tenantRecords->findings($user)
            ->with(['diagnosticRun:id,integration_id', 'diagnosticRun.integration:id,name'])
            ->currentIssues()
            ->active()
            ->notIgnored()
            ->get([
                'id',
                'diagnostic_run_id',
                'tenant_id',
                'fingerprint',
                'issue_key',
                'fix_mode',
                'severity',
                'title',
                'status',
                'ignored_until',
                'merged_into_finding_id',
                'created_at',
            ]);
    }

    public function forget(?User $user = null): void
    {
        if ($user === null) {
            $this->openByUser = [];

            return;
        }

        unset($this->openByUser[(string) $user->getKey()]);
    }
}
