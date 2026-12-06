<?php

namespace App\Http\Controllers;

use App\Models\DiagnosticRun;
use App\Models\SafeActionExecution;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Ai\OpenAiConfiguration;
use App\Services\Dashboard\NextStepPresenter;
use App\Services\Diagnostics\CurrentOpenFindingsLoader;
use App\Services\Health\HealthDashboardPresenter;
use App\Services\Tenancy\GettingStartedChecklist;
use App\Services\Tenancy\OnboardingProgress;
use App\Services\Tenancy\TenantRecordQuery;
use App\Support\Database\JsonPathExpression;
use App\Support\WhmcsAddonPackageSigner;
use App\Support\WhmcsAddonVersion;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(
        WhmcsAddonPackageSigner $signer,
        OpenAiConfiguration $openAi,
        OnboardingProgress $onboardingProgress,
        GettingStartedChecklist $gettingStartedChecklist,
        HealthDashboardPresenter $healthPresenter,
        NextStepPresenter $nextStepPresenter,
        CurrentOpenFindingsLoader $openFindings,
    ): Response {
        /** @var User|null $user */
        $user = Auth::user();
        $tenantRecords = app(TenantRecordQuery::class);

        $latestRuns = $tenantRecords->runs($user)
            ->select([
                'diagnostic_runs.id',
                'diagnostic_runs.integration_id',
                'diagnostic_runs.tenant_id',
                'diagnostic_runs.snapshot_uuid',
                'diagnostic_runs.status',
                'diagnostic_runs.collected_at',
                'diagnostic_runs.received_at',
                JsonPathExpression::whmcsVersion(),
            ])
            ->with('integration:id,name')
            ->withCount('findings')
            ->latest('received_at')
            ->limit(6)
            ->get()
            ->map(fn (DiagnosticRun $run): array => [
                'id' => $run->id,
                'snapshot_uuid' => $run->snapshot_uuid,
                'status' => $run->status,
                'collected_at' => $run->collected_at?->toIso8601String(),
                'received_at' => $run->received_at?->toIso8601String(),
                'whmcs_version' => is_string($run->getAttribute('whmcs_version')) && $run->getAttribute('whmcs_version') !== ''
                    ? (string) $run->getAttribute('whmcs_version')
                    : 'Unknown',
                'findings_count' => $run->findings_count,
                'integration_name' => $run->integration->name,
            ]);

        $signingConfigured = $signer->isConfigured();

        $open = $openFindings->openForUser($user);
        $openCount = $open->count();
        $criticalCount = $open->filter(
            fn ($finding): bool => strtolower((string) $finding->severity) === 'critical'
        )->count();

        $integrationIds = $tenantRecords->integrations($user)->pluck('id');
        $analyzedExists = $tenantRecords->runs($user)->where('status', 'analyzed')->exists();
        $lastScanClean = $analyzedExists && $openCount === 0;

        $awaitingSafeActions = $integrationIds->isEmpty()
            ? 0
            : SafeActionExecution::query()
                ->whereIn('integration_id', $integrationIds)
                ->where('status', SafeActionExecution::STATUS_AWAITING_AGENT)
                ->count();
        $needsRecheck = $integrationIds->isEmpty()
            ? 0
            : SafeActionExecution::query()
                ->whereIn('integration_id', $integrationIds)
                ->where('status', SafeActionExecution::STATUS_COMPLETED)
                ->count();

        return Inertia::render('dashboard', [
            'stats' => [
                'active_integrations' => $tenantRecords->integrations($user)->where('status', 'active')->count(),
                'total_runs' => $tenantRecords->runs($user)->count(),
                'open_findings' => $openCount,
                'critical_findings' => $criticalCount,
                'awaiting_safe_actions' => $awaitingSafeActions,
                'needs_recheck' => $needsRecheck,
            ],
            'health' => $healthPresenter->healthCard($user, $lastScanClean),
            'needsYouNow' => Inertia::defer(fn () => $healthPresenter->needsYouNow($user)),
            'timeSaved' => Inertia::defer(fn () => $healthPresenter->timeSavedThisMonth($user)),
            'recovered' => Inertia::defer(fn () => $healthPresenter->recoveredThisMonth($user)),
            'installations' => Inertia::defer(fn () => $healthPresenter->installationsStatus($user)),
            'latestRuns' => $latestRuns,
            'addon' => [
                'version' => WhmcsAddonVersion::packaged(),
                'download_available' => class_exists(\ZipArchive::class) && $signingConfigured,
                'ai_configured' => $openAi->isConfigured(),
            ],
            'onboarding' => $this->onboardingChecklist($user, $onboardingProgress),
            'gettingStarted' => $gettingStartedChecklist->forOwner($user),
            'nextStep' => $nextStepPresenter->forUser($user),
        ]);
    }

    /**
     * @return array{needed: bool, tenant_id: ?string, steps: array{workspace: bool, plan: bool, whmcs: bool, first_scan: bool}}|null
     */
    private function onboardingChecklist(?User $user, OnboardingProgress $onboardingProgress): ?array
    {
        if ($user === null) {
            return null;
        }

        $membership = $user->tenantMemberships()
            ->where('status', TenantMembership::STATUS_ACTIVE)
            ->where('role', TenantMembership::ROLE_OWNER)
            ->whereHas('tenant', fn ($query) => $query->where('status', Tenant::STATUS_ACTIVE))
            ->with('tenant')
            ->orderBy('created_at')
            ->first();

        if ($membership === null) {
            return null;
        }

        /** @var Tenant $tenant */
        $tenant = $membership->tenant;
        $progress = $onboardingProgress->forTenant($tenant);

        return [
            'needed' => $progress['needed'],
            'tenant_id' => $progress['tenant_id'],
            'steps' => $progress['steps'],
        ];
    }
}
