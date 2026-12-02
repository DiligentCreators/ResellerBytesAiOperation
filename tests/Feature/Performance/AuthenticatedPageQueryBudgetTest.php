<?php

use App\Models\DiagnosticFinding;
use App\Models\DiagnosticRun;
use App\Models\SafeActionExecution;
use App\Models\Tenant;
use App\Models\TenantAlertChannel;
use App\Models\TenantMembership;
use App\Models\TenantNotification;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Models\WhmcsHealthSnapshot;
use App\Models\WhmcsIntegration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @return array{owner: User, tenant: Tenant}
 */
function createHeavyAuthWorkspace(): array
{
    $owner = User::factory()->withTwoFactor()->create([
        'email_verified_at' => now(),
        'tour_completed_at' => now()->subDay(),
    ]);

    $tenant = Tenant::create([
        'name' => 'Heavy Auth Workspace',
        'slug' => 'heavy-auth-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
        'created_by_user_id' => $owner->id,
        'onboarding_completed_at' => now()->subDays(3),
        'timezone' => 'UTC',
    ]);

    $tenant->memberships()->create([
        'user_id' => $owner->id,
        'role' => TenantMembership::ROLE_OWNER,
        'status' => TenantMembership::STATUS_ACTIVE,
        'accepted_at' => now(),
    ]);

    TenantSubscription::create([
        'tenant_id' => $tenant->id,
        'status' => 'active',
        'plan_code' => 'growth',
        'billing_mode' => 'manual',
        'currency' => 'USD',
        'unit_amount_minor' => 14900,
        'entitlements' => [
            'diagnostics.analysis' => true,
            'safe_actions.enabled' => true,
            'fixes.guided' => true,
            'fixes.one_click' => true,
            'fixes.bulk' => true,
            'reports.value' => true,
            'limits' => ['integrations' => 10, 'members' => 20, 'diagnostics_per_period' => 500, 'retention_days' => 90],
        ],
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    $largePayload = [
        'system' => ['whmcs_version' => '8.13.7', 'php_version' => '8.2.28'],
        'whmcs' => [
            'billing' => [
                'recovered_paid_7d_total' => '250.00',
                'overdue_unpaid_count' => 12,
                'clients' => array_fill(0, 80, ['id' => 1, 'balance' => '10.00']),
            ],
            'services' => [
                'suspended_with_paid_invoices' => [
                    'count' => 4,
                    'service_ids' => range(100, 140),
                ],
            ],
            'module_queue' => ['pending_count' => 7],
            'tickets' => ['sla_breaches' => ['count' => 2, 'ticket_ids' => [1, 2]]],
            'domains' => ['renewal_failed' => ['count' => 1]],
        ],
        'host' => [
            'disk_free_percent' => 18.5,
            'load' => array_fill(0, 40, ['avg' => 1.2]),
        ],
        'noise' => str_repeat('x', 12000),
    ];

    $integrations = [];
    for ($i = 1; $i <= 4; $i++) {
        $integrations[] = WhmcsIntegration::create([
            'owner_user_id' => $owner->id,
            'tenant_id' => $tenant->id,
            'name' => "Heavy WHMCS {$i}",
            'status' => 'active',
            'secret' => bin2hex(random_bytes(32)),
            'secret_version' => 1,
            'addon_version' => '1.2.4',
            'heartbeat_state' => WhmcsIntegration::HEARTBEAT_STATE_OK,
            'last_heartbeat_at' => now()->subMinutes(5),
            'last_seen_at' => now()->subMinutes(5),
        ]);
    }

    $findingCount = 0;
    foreach ($integrations as $index => $integration) {
        $latestRun = null;

        for ($runIndex = 0; $runIndex < 6; $runIndex++) {
            $receivedAt = now()->subDays($runIndex)->subHours($index);
            $run = DiagnosticRun::create([
                'integration_id' => $integration->id,
                'tenant_id' => $tenant->id,
                'snapshot_uuid' => (string) Str::uuid(),
                'schema_version' => '1.1',
                'addon_version' => '1.2.4',
                'status' => 'analyzed',
                'collected_at' => $receivedAt,
                'received_at' => $receivedAt,
                'payload' => $largePayload,
                'payload_sha256' => hash('sha256', 'heavy-'.$integration->id.'-'.$runIndex),
                'analysis_summary' => 'ok',
            ]);
            $latestRun ??= $run;

            // Keep historical copies so currentIssues continuity has work to do.
            for ($copy = 0; $copy < 3; $copy++) {
                if ($findingCount >= 55) {
                    continue;
                }

                $severity = match ($findingCount % 5) {
                    0 => 'critical',
                    1, 2 => 'warning',
                    default => 'info',
                };

                DiagnosticFinding::create([
                    'diagnostic_run_id' => $run->id,
                    'tenant_id' => $tenant->id,
                    'fingerprint' => hash('sha256', "issue-{$integration->id}-{$copy}"),
                    'issue_key' => $copy === 0 ? 'storage.disk_low' : 'service.suspended_but_paid',
                    'source' => 'rule',
                    'affected_count' => 2,
                    'fix_mode' => $copy === 0 ? 'guided' : 'one_click',
                    'category' => 'host',
                    'severity' => $severity,
                    'title' => "Finding {$findingCount}",
                    'summary' => str_repeat('summary ', 20),
                    'evidence' => ['blob' => str_repeat('e', 500)],
                    'status' => $runIndex === 0
                        ? DiagnosticFinding::STATUS_OPEN
                        : DiagnosticFinding::STATUS_RESOLVED,
                    'resolved_at' => $runIndex === 0 ? null : $receivedAt,
                ]);
                $findingCount++;
            }
        }

        WhmcsHealthSnapshot::create([
            'tenant_id' => $tenant->id,
            'integration_id' => $integration->id,
            'diagnostic_run_id' => $latestRun?->id,
            'captured_at' => now(),
            'captured_on' => now()->toDateString(),
            'score' => 55 - $index,
            'critical_count' => 1,
            'warning_count' => 2,
            'info_count' => 1,
            'metrics' => ['heartbeat_state' => 'ok'],
        ]);

        SafeActionExecution::create([
            'tenant_id' => $tenant->id,
            'integration_id' => $integration->id,
            'finding_id' => null,
            'action_key' => 'service_unsuspend_paid',
            'mode' => SafeActionExecution::MODE_ONE_CLICK,
            'status' => SafeActionExecution::STATUS_AWAITING_AGENT,
            'risk_level' => 'low',
            'requested_by_user_id' => $owner->id,
            'requires_password_confirm' => false,
            'input' => [],
            'requested_at' => now()->subHour(),
        ]);
    }

    TenantAlertChannel::query()->create([
        'tenant_id' => $tenant->id,
        'type' => TenantAlertChannel::TYPE_EMAIL,
        'name' => 'Ops email',
        'target' => $owner->email,
        'events' => ['critical_finding'],
        'enabled' => true,
    ]);

    for ($n = 0; $n < 8; $n++) {
        TenantNotification::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'event_type' => 'finding.critical',
            'notification_key' => 'heavy-'.$n.'-'.uniqid(),
            'payload' => ['title' => "Notification {$n}", 'body' => 'Body'],
        ]);
    }

    return compact('owner', 'tenant');
}

/**
 * @return array{count: int, ms: float}
 */
function measureAuthenticatedGet(string $uri): array
{
    $queries = 0;
    DB::flushQueryLog();
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });

    $started = hrtime(true);
    test()->get($uri)->assertOk();
    $elapsedMs = (hrtime(true) - $started) / 1_000_000;

    return [
        'count' => $queries,
        'ms' => $elapsedMs,
    ];
}

it('keeps main authenticated Inertia pages under query budgets with a heavy tenant', function () {
    $workspace = createHeavyAuthWorkspace();
    $this->actingAs($workspace['owner']);

    // Generous ceilings over measured heavy-tenant runs (see RB_DUMP_QUERY_BUDGET=1).
    $budgets = [
        '/dashboard' => 60,
        '/fix-center' => 45,
        '/findings' => 35,
        '/integrations' => 25,
        '/diagnostic-runs' => 25,
        '/reports' => 40,
        "/tenants/{$workspace['tenant']->id}/billing" => 40,
        "/tenants/{$workspace['tenant']->id}/settings" => 25,
    ];

    $report = [];
    foreach ($budgets as $uri => $maxQueries) {
        $measurement = measureAuthenticatedGet($uri);
        $report[$uri] = $measurement;

        expect($measurement['count'])->toBeLessThanOrEqual(
            $maxQueries,
            sprintf('%s used %d queries (budget %d) in %.1fms', $uri, $measurement['count'], $maxQueries, $measurement['ms']),
        )->and($measurement['ms'])->toBeLessThan(5000);
    }

    $lines = collect($report)
        ->map(fn (array $row, string $uri): string => sprintf('%s => %d queries / %.1f ms', $uri, $row['count'], $row['ms']))
        ->implode('; ');

    expect($lines)->not->toBe('')
        ->and(count($report))->toBe(count($budgets));

    if (getenv('RB_DUMP_QUERY_BUDGET') === '1') {
        fwrite(STDERR, $lines.PHP_EOL);
    }
});

it('does not load diagnostic run payload blobs on list pages', function () {
    $workspace = createHeavyAuthWorkspace();
    $this->actingAs($workspace['owner']);

    $payloadQueries = 0;
    DB::listen(static function ($query) use (&$payloadQueries): void {
        $sql = strtolower($query->sql);
        if (str_contains($sql, 'from "diagnostic_runs"') || str_contains($sql, 'from `diagnostic_runs`') || str_contains($sql, 'from diagnostic_runs')) {
            // Selecting payload on list pages is the regression we guard against.
            if (preg_match('/\bpayload\b/', $sql) === 1 && ! str_contains($sql, 'json_extract') && ! str_contains($sql, "->>'")) {
                $payloadQueries++;
            }
        }
    });

    $this->get('/diagnostic-runs')->assertOk();
    $this->get('/dashboard')->assertOk();

    expect($payloadQueries)->toBe(0);
});
