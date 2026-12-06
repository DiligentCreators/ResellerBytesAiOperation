<?php

namespace App\Services\Health;

use App\Models\DiagnosticFinding;
use App\Models\DiagnosticRun;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Models\WhmcsHealthSnapshot;
use App\Models\WhmcsIntegration;
use App\Services\Dashboard\TenantDashboardCache;
use App\Services\Dashboard\TopOpenFindingSelector;
use App\Services\Diagnostics\CurrentOpenFindingsLoader;
use App\Services\Diagnostics\WhmcsIssueCatalog;
use App\Services\Tenancy\TenantRecordQuery;
use App\Support\Database\JsonPathExpression;
use Illuminate\Support\Collection;

class HealthDashboardPresenter
{
    private ?Tenant $resolvedPrimaryTenant = null;

    private bool $primaryTenantResolved = false;

    public function __construct(
        private readonly TenantRecordQuery $tenantRecords,
        private readonly TimeSavedCalculator $timeSaved,
        private readonly TopOpenFindingSelector $topOpenFindingSelector,
        private readonly CurrentOpenFindingsLoader $openFindings,
        private readonly TenantDashboardCache $dashboardCache,
    ) {}

    /**
     * @return array{
     *     score: int|null,
     *     change_vs_last_week: int|null,
     *     sparkline: list<array{date: string, score: int}>,
     *     last_scan_clean: bool,
     *     open_critical_count: int,
     *     open_warning_count: int,
     *     open_info_count: int,
     *     open_total_count: int,
     *     top_open_finding: array{id: string, title: string}|null,
     *     low_score_message: string|null,
     *     low_score_next_step: string|null
     * }
     */
    public function healthCard(?User $user, bool $lastScanClean): array
    {
        $emptyExplanation = [
            'open_critical_count' => 0,
            'open_warning_count' => 0,
            'open_info_count' => 0,
            'open_total_count' => 0,
            'top_open_finding' => null,
            'low_score_message' => null,
            'low_score_next_step' => null,
        ];

        $tenant = $this->primaryTenant($user);
        if ($tenant === null) {
            return [
                'score' => null,
                'change_vs_last_week' => null,
                'sparkline' => [],
                'last_scan_clean' => $lastScanClean,
                ...$emptyExplanation,
            ];
        }

        $openFindings = $this->openFindings->openForUser($user);
        $openCounts = $this->countSeverities($openFindings);
        $topFinding = $this->mapTopFinding($openFindings);

        $cached = $this->dashboardCache->remember(
            (string) $tenant->id,
            'health_card',
            function () use ($tenant): array {
                $from = now('UTC')->subDays(29)->startOfDay();
                $rows = WhmcsHealthSnapshot::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereDate('captured_on', '>=', $from->toDateString())
                    ->orderBy('captured_on')
                    ->get(['captured_on', 'score']);

                $byDay = [];
                foreach ($rows as $row) {
                    $day = $row->captured_on?->toDateString();
                    if ($day === null) {
                        continue;
                    }
                    $byDay[$day] ??= ['sum' => 0, 'count' => 0];
                    $byDay[$day]['sum'] += (int) $row->score;
                    $byDay[$day]['count']++;
                }

                $sparkline = [];
                for ($i = 29; $i >= 0; $i--) {
                    $day = now('UTC')->subDays($i)->toDateString();
                    if (! isset($byDay[$day])) {
                        continue;
                    }
                    $sparkline[] = [
                        'date' => $day,
                        'score' => (int) round($byDay[$day]['sum'] / max(1, $byDay[$day]['count'])),
                    ];
                }

                $latest = $sparkline === [] ? null : $sparkline[array_key_last($sparkline)]['score'];
                $weekAgoDay = now('UTC')->subDays(7)->toDateString();
                $weekAgo = null;
                foreach ($sparkline as $point) {
                    if ($point['date'] <= $weekAgoDay) {
                        $weekAgo = $point['score'];
                    }
                }

                return [
                    'score' => $latest,
                    'change_vs_last_week' => ($latest !== null && $weekAgo !== null) ? ($latest - $weekAgo) : null,
                    'sparkline' => $sparkline,
                ];
            },
        );

        $explanation = $this->lowScoreExplanation($cached['score'], $openCounts, $topFinding);

        return [
            'score' => $cached['score'],
            'change_vs_last_week' => $cached['change_vs_last_week'],
            'sparkline' => $cached['sparkline'],
            'last_scan_clean' => $lastScanClean,
            'open_critical_count' => $openCounts['critical'],
            'open_warning_count' => $openCounts['warning'],
            'open_info_count' => $openCounts['info'],
            'open_total_count' => $openCounts['total'],
            'top_open_finding' => $topFinding,
            'low_score_message' => $explanation['message'],
            'low_score_next_step' => $explanation['next_step'],
        ];
    }

    /**
     * @return list<array{
     *     id: string,
     *     title: string,
     *     severity: string,
     *     issue_key: string|null,
     *     fix_mode: string|null,
     *     priority: int,
     *     installation: string|null,
     *     primary_action: 'fix_now'|'start_guide'|'review'
     * }>
     */
    public function needsYouNow(?User $user, int $limit = 3): array
    {
        $findings = $this->openFindings->openForUser($user);

        /** @var list<array{id: string, title: string, severity: string, issue_key: string|null, fix_mode: string|null, priority: int, installation: string|null, primary_action: 'fix_now'|'start_guide'|'review'}> $items */
        $items = [];
        foreach ($findings as $finding) {
            $issueKey = $finding->issue_key;
            $priority = is_string($issueKey) && $issueKey !== ''
                ? WhmcsIssueCatalog::getInt($issueKey, 'priority', 999)
                : 999;
            $fixMode = $finding->fix_mode
                ?? (is_string($issueKey) ? WhmcsIssueCatalog::getString($issueKey, 'fix_mode') : null);
            $primary = match ($fixMode) {
                'one_click', 'bulk' => 'fix_now',
                'guided' => 'start_guide',
                default => 'review',
            };

            $items[] = [
                'id' => $finding->id,
                'title' => is_string($issueKey) && $issueKey !== ''
                    ? (WhmcsIssueCatalog::getString($issueKey, 'title') ?? $finding->title)
                    : $finding->title,
                'severity' => $finding->severity,
                'issue_key' => $issueKey,
                'fix_mode' => $fixMode,
                'priority' => $priority,
                'installation' => $finding->diagnosticRun?->integration?->name,
                'primary_action' => $primary,
            ];
        }

        usort($items, static function (array $left, array $right): int {
            return [$left['priority'], $left['severity']] <=> [$right['priority'], $right['severity']];
        });

        return array_values(array_slice($items, 0, $limit));
    }

    /**
     * @return array{
     *     hours: float,
     *     hours_display: string,
     *     value_usd: float,
     *     value_display: string,
     *     hourly_rate_usd: int
     * }|null
     */
    public function timeSavedThisMonth(?User $user): ?array
    {
        $tenant = $this->primaryTenant($user);
        if ($tenant === null) {
            return null;
        }

        $result = $this->timeSaved->forTenantMonth($tenant);

        return [
            'hours' => $result['hours'],
            'hours_display' => $result['hours_display'],
            'value_usd' => $result['value_usd'],
            'value_display' => $result['value_display'],
            'hourly_rate_usd' => $result['hourly_rate_usd'],
        ];
    }

    /**
     * Sum of recovered_paid_7d_total from the latest snapshot per installation this month.
     *
     * @return array{amount: float, display: string}|null
     */
    public function recoveredThisMonth(?User $user): ?array
    {
        $tenant = $this->primaryTenant($user);
        if ($tenant === null) {
            return null;
        }

        /** @var array{amount: float, display: string}|null $cached */
        $cached = $this->dashboardCache->remember(
            (string) $tenant->id,
            'recovered_month',
            function () use ($tenant): ?array {
                $start = now('UTC')->startOfMonth();
                $candidates = DiagnosticRun::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('received_at', '>=', $start)
                    ->orderByDesc('received_at')
                    ->get(['id', 'integration_id']);

                $latestIds = [];
                foreach ($candidates as $run) {
                    if (isset($latestIds[$run->integration_id])) {
                        continue;
                    }
                    $latestIds[$run->integration_id] = $run->id;
                }

                if ($latestIds === []) {
                    return null;
                }

                $rows = DiagnosticRun::query()
                    ->whereIn('id', array_values($latestIds))
                    ->select([
                        'id',
                        JsonPathExpression::recoveredPaid7dTotal(),
                    ])
                    ->get();

                $total = 0.0;
                $hasData = false;
                foreach ($rows as $row) {
                    $raw = $row->getAttribute('recovered_paid_7d_total');
                    if (! is_numeric($raw) && ! (is_string($raw) && is_numeric($raw))) {
                        continue;
                    }
                    $hasData = true;
                    $total += (float) $raw;
                }

                if (! $hasData || $total <= 0) {
                    return null;
                }

                return [
                    'amount' => round($total, 2),
                    'display' => number_format($total, 2, '.', ''),
                ];
            },
        );

        return $cached;
    }

    /**
     * @return list<array{
     *     id: string,
     *     name: string,
     *     status: string,
     *     heartbeat_state: string,
     *     last_heartbeat_at: string|null,
     *     last_seen_at: string|null,
     *     runs_count: int,
     *     open_findings: int,
     *     addon_version: string|null
     * }>
     */
    public function installationsStatus(?User $user): array
    {
        $openByIntegration = $this->openFindings->openForUser($user)
            ->groupBy(fn (DiagnosticFinding $finding): string => (string) $finding->diagnosticRun->integration_id)
            ->map->count();

        $integrations = $this->tenantRecords->integrations($user)
            ->withCount(['diagnosticRuns as diagnostic_runs_count'])
            ->orderBy('name')
            ->limit(12)
            ->get();

        $items = [];
        foreach ($integrations as $integration) {
            $items[] = [
                'id' => $integration->id,
                'name' => $integration->name,
                'status' => $integration->status,
                'heartbeat_state' => $integration->heartbeat_state ?? WhmcsIntegration::HEARTBEAT_STATE_UNKNOWN,
                'last_heartbeat_at' => $integration->last_heartbeat_at?->toIso8601String(),
                'last_seen_at' => $integration->last_seen_at?->toIso8601String(),
                'runs_count' => (int) $integration->diagnostic_runs_count,
                'open_findings' => (int) ($openByIntegration[(string) $integration->id] ?? 0),
                'addon_version' => $integration->addon_version,
            ];
        }

        return $items;
    }

    /**
     * @param  Collection<int, DiagnosticFinding>  $findings
     * @return array{critical: int, warning: int, info: int, total: int}
     */
    private function countSeverities(Collection $findings): array
    {
        $critical = 0;
        $warning = 0;
        $info = 0;

        foreach ($findings as $finding) {
            $severity = strtolower((string) $finding->severity);
            if ($severity === 'critical') {
                $critical++;
            } elseif ($severity === 'warning') {
                $warning++;
            } else {
                $info++;
            }
        }

        return [
            'critical' => $critical,
            'warning' => $warning,
            'info' => $info,
            'total' => $critical + $warning + $info,
        ];
    }

    /**
     * @param  Collection<int, DiagnosticFinding>  $findings
     * @return array{id: string, title: string}|null
     */
    private function mapTopFinding(Collection $findings): ?array
    {
        $top = $this->topOpenFindingSelector->select($findings);
        if ($top === null) {
            return null;
        }

        return [
            'id' => $top['id'],
            'title' => $top['title'],
        ];
    }

    /**
     * @param  array{critical: int, warning: int, info: int, total: int}  $counts
     * @param  array{id: string, title: string}|null  $topFinding
     * @return array{message: string|null, next_step: string|null}
     */
    private function lowScoreExplanation(?int $score, array $counts, ?array $topFinding): array
    {
        if ($score === null || $score >= 20) {
            return ['message' => null, 'next_step' => null];
        }

        $reason = match (true) {
            $counts['critical'] === 1 => '1 critical problem is open',
            $counts['critical'] > 1 => sprintf('%d critical problems are open', $counts['critical']),
            $counts['total'] === 1 => '1 open problem needs attention',
            $counts['total'] > 1 => sprintf('%d open problems need attention', $counts['total']),
            default => 'open problems need attention',
        };

        $message = sprintf('Your score is %d because %s.', $score, $reason);

        $nextStep = $topFinding !== null
            ? sprintf("Next step: fix '%s' in Fix Center.", $topFinding['title'])
            : 'Next step: open Fix Center and clear the top problem.';

        return [
            'message' => $message,
            'next_step' => $nextStep,
        ];
    }

    private function primaryTenant(?User $user): ?Tenant
    {
        if ($this->primaryTenantResolved) {
            return $this->resolvedPrimaryTenant;
        }

        $this->primaryTenantResolved = true;

        if ($user === null) {
            return $this->resolvedPrimaryTenant = null;
        }

        $membership = $user->tenantMemberships()
            ->where('status', TenantMembership::STATUS_ACTIVE)
            ->whereHas('tenant', fn ($q) => $q->where('status', Tenant::STATUS_ACTIVE))
            ->with('tenant')
            ->orderBy('created_at')
            ->first();

        return $this->resolvedPrimaryTenant = $membership?->tenant;
    }
}
