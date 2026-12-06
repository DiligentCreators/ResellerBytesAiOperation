<?php

namespace App\Http\Controllers;

use App\Jobs\AnalyzeDiagnosticRun;
use App\Models\DiagnosticRun;
use App\Services\Ai\OpenAiConfiguration;
use App\Services\Audit\AuditEventWriter;
use App\Services\Tenancy\TenantEntitlementService;
use App\Services\Tenancy\TenantRecordQuery;
use App\Services\Tenancy\TenantRoleAuthorization;
use App\Support\AssertsTenantDiagnosticsAccess;
use App\Support\Database\JsonPathExpression;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class DiagnosticRunController extends Controller
{
    public function index(): Response
    {
        AssertsTenantDiagnosticsAccess::forIndex(Auth::user());

        $runs = app(TenantRecordQuery::class)->runs(Auth::user())
            ->select([
                'diagnostic_runs.id',
                'diagnostic_runs.integration_id',
                'diagnostic_runs.tenant_id',
                'diagnostic_runs.snapshot_uuid',
                'diagnostic_runs.status',
                'diagnostic_runs.received_at',
                JsonPathExpression::whmcsVersion(),
            ])
            ->with('integration:id,name')
            ->withCount('findings')
            ->latest('received_at')
            ->paginate(20)
            ->through(fn (DiagnosticRun $run): array => [
                'id' => $run->id,
                'snapshot_uuid' => $run->snapshot_uuid,
                'status' => $run->status,
                'whmcs_version' => is_string($run->getAttribute('whmcs_version')) && $run->getAttribute('whmcs_version') !== ''
                    ? (string) $run->getAttribute('whmcs_version')
                    : 'Unknown',
                'received_at' => $run->received_at?->toIso8601String(),
                'findings_count' => $run->findings_count,
                'integration_name' => $run->integration->name,
            ]);

        return Inertia::render('diagnostic-runs/index', [
            'runs' => $runs,
        ]);
    }

    public function reanalyze(DiagnosticRun $diagnosticRun): RedirectResponse
    {
        $integration = $diagnosticRun->integration()->first();
        if ($integration === null || ! app(TenantRecordQuery::class)->runs(Auth::user())->whereKey($diagnosticRun->id)->exists()) {
            throw new NotFoundHttpException;
        }

        if ($integration->tenant_id === null) {
            abort_unless((int) $integration->owner_user_id === (int) Auth::id(), 404);
        } else {
            app(TenantRoleAuthorization::class)->require(Auth::user(), $integration->tenant_id, 'diagnostics.reanalyze');
            app(TenantEntitlementService::class)->requireFeature($integration->tenant_id, 'diagnostics.reanalyze');
        }
        abort_unless(app(OpenAiConfiguration::class)->isConfigured(), 503, 'AI analysis is not configured.');

        $expired = false;
        $queued = DB::transaction(function () use ($diagnosticRun, $integration, &$expired): bool {
            $run = DiagnosticRun::query()
                ->whereKey($diagnosticRun->id)
                ->whereHas('integration', function ($query) use ($integration): void {
                    $query->whereKey($integration->id)->where('tenant_id', $integration->tenant_id);
                    if ($integration->tenant_id === null) {
                        $query->where('owner_user_id', Auth::id());
                    }
                })
                ->lockForUpdate()
                ->firstOrFail();

            if ($run->received_at === null || $run->received_at->lessThanOrEqualTo(now('UTC')->subDays(365))) {
                $expired = true;

                return false;
            }

            if (! in_array($run->status, ['received', 'analysis_failed', 'analysis_skipped'], true)) {
                return false;
            }

            if ($integration->tenant_id !== null) {
                app(TenantRoleAuthorization::class)->require(Auth::user(), $integration->tenant_id, 'diagnostics.reanalyze');
                app(TenantEntitlementService::class)->requireFeature($integration->tenant_id, 'diagnostics.reanalyze');
            }

            $run->forceFill(['status' => 'queued'])->save();

            app(AuditEventWriter::class)->append([
                'actor_type' => 'user',
                'actor_id' => (string) Auth::id(),
                'event_type' => 'diagnostic_run.analysis_requested',
                'subject_type' => 'diagnostic_run',
                'subject_id' => $run->id,
                'tenant_id' => $integration->tenant_id,
                'metadata' => [],
                'occurred_at' => now(),
            ]);

            return true;
        });

        if (! $queued) {
            return back()->withErrors([
                'analysis' => $expired
                    ? 'This diagnostic run has reached the 365-day retention deadline and cannot be reanalyzed.'
                    : 'This diagnostic run is already being analyzed, queued, or has completed analysis.',
            ]);
        }

        try {
            AnalyzeDiagnosticRun::dispatch($diagnosticRun->id, (int) Auth::id(), $integration->tenant_id)->afterCommit();
        } catch (Throwable $exception) {
            DiagnosticRun::query()
                ->whereKey($diagnosticRun->id)
                ->whereHas('integration', fn ($query) => $query->whereKey($integration->id)->where('tenant_id', $integration->tenant_id))
                ->where('status', 'queued')
                ->update([
                    'status' => 'analysis_failed',
                    'updated_at' => now(),
                ]);

            Log::warning('Manual diagnostic analysis could not be queued.', [
                'diagnostic_run_id' => $diagnosticRun->id,
                'exception_class' => $exception::class,
            ]);

            return back()->withErrors([
                'analysis' => 'The analysis queue is unavailable. The snapshot has been preserved.',
            ]);
        }

        return back()->with('success', 'Diagnostic analysis has been queued.');
    }

    public function show(DiagnosticRun $diagnosticRun): Response
    {
        $this->authorizeRun($diagnosticRun);
        $diagnosticRun->load([
            'integration:id,name',
            'findings.recommendations',
        ]);

        return Inertia::render('diagnostic-runs/show', [
            'run' => [
                'id' => $diagnosticRun->id,
                'snapshot_uuid' => $diagnosticRun->snapshot_uuid,
                'schema_version' => $diagnosticRun->schema_version,
                'addon_version' => $diagnosticRun->addon_version,
                'status' => $diagnosticRun->status,
                'collected_at' => $diagnosticRun->collected_at?->toIso8601String(),
                'received_at' => $diagnosticRun->received_at?->toIso8601String(),
                'payload' => $diagnosticRun->payload,
                'integration_name' => $diagnosticRun->integration->name,
                'ai_configured' => app(OpenAiConfiguration::class)->isConfigured(),
                'analysis_summary' => $diagnosticRun->analysis_summary,
                'analysis_error_code' => $diagnosticRun->analysis_error_code,
                'no_findings_reason' => $diagnosticRun->no_findings_reason,
                'last_scan_clean' => $diagnosticRun->status === 'analyzed' && $diagnosticRun->findings->isEmpty(),
                'findings' => $diagnosticRun->findings->map(fn ($finding): array => [
                    'id' => $finding->id,
                    'title' => $finding->title,
                    'severity' => $finding->severity,
                    'status' => $finding->status,
                    'summary' => $finding->summary,
                ]),
            ],
        ]);
    }

    private function authorizeRun(DiagnosticRun $run): void
    {
        if (! app(TenantRecordQuery::class)->runs(Auth::user())->whereKey($run->id)->exists()) {
            throw new NotFoundHttpException;
        }
    }
}
