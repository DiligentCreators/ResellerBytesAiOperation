<?php

use App\Events\CriticalFindingRaised;
use App\Models\DiagnosticFinding;
use App\Models\DiagnosticRun;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Models\WhmcsIntegration;
use App\Services\Alerts\CriticalFindingAlertGate;
use App\Services\Diagnostics\FindingContinuityService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

function createCriticalAlertGateWorkspace(): array
{
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $tenant = Tenant::create([
        'name' => 'Critical Gate Workspace',
        'slug' => 'critical-gate-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
        'created_by_user_id' => $owner->id,
    ]);
    $tenant->memberships()->create([
        'user_id' => $owner->id,
        'role' => TenantMembership::ROLE_OWNER,
        'status' => TenantMembership::STATUS_ACTIVE,
        'accepted_at' => now(),
    ]);

    $integration = WhmcsIntegration::create([
        'owner_user_id' => $owner->id,
        'tenant_id' => $tenant->id,
        'name' => 'Primary WHMCS',
        'status' => 'active',
        'secret' => bin2hex(random_bytes(32)),
        'secret_version' => 1,
    ]);

    return compact('owner', 'tenant', 'integration');
}

function createCriticalFindingForRun(DiagnosticRun $run, string $tenantId, string $fingerprint, string $severity = 'critical'): DiagnosticFinding
{
    return DiagnosticFinding::create([
        'diagnostic_run_id' => $run->id,
        'tenant_id' => $tenantId,
        'fingerprint' => $fingerprint,
        'issue_key' => 'cron.not_running',
        'source' => DiagnosticFinding::SOURCE_RULE,
        'category' => 'cron',
        'severity' => $severity,
        'title' => 'System cron is not running',
        'summary' => 'WHMCS system cron appears overdue.',
        'evidence' => [],
        'status' => DiagnosticFinding::STATUS_OPEN,
    ]);
}

it('raises once for a new critical finding', function () {
    Event::fake([CriticalFindingRaised::class]);
    $workspace = createCriticalAlertGateWorkspace();

    $run = DiagnosticRun::create([
        'integration_id' => $workspace['integration']->id,
        'tenant_id' => $workspace['tenant']->id,
        'snapshot_uuid' => (string) Str::uuid(),
        'schema_version' => '1.1',
        'addon_version' => '1.2.1',
        'status' => 'analyzed',
        'collected_at' => now(),
        'received_at' => now(),
        'payload' => ['system' => []],
        'payload_sha256' => hash('sha256', 'gate-a'),
    ]);

    $finding = createCriticalFindingForRun($run, $workspace['tenant']->id, hash('sha256', 'cron-fingerprint'));

    app(CriticalFindingAlertGate::class)->maybeRaise($finding);

    Event::assertDispatched(CriticalFindingRaised::class, fn (CriticalFindingRaised $event): bool => $event->findingId === $finding->id);
});

it('does not re-raise after supersede for the same still-open critical issue', function () {
    Event::fake([CriticalFindingRaised::class]);
    $workspace = createCriticalAlertGateWorkspace();
    $fingerprint = hash('sha256', 'cron-fingerprint-continue');

    $firstRun = DiagnosticRun::create([
        'integration_id' => $workspace['integration']->id,
        'tenant_id' => $workspace['tenant']->id,
        'snapshot_uuid' => (string) Str::uuid(),
        'schema_version' => '1.1',
        'addon_version' => '1.2.1',
        'status' => 'analyzed',
        'collected_at' => now()->subMinutes(10),
        'received_at' => now()->subMinutes(10),
        'payload' => ['system' => []],
        'payload_sha256' => hash('sha256', 'gate-b1'),
    ]);
    $first = createCriticalFindingForRun($firstRun, $workspace['tenant']->id, $fingerprint);

    $secondRun = DiagnosticRun::create([
        'integration_id' => $workspace['integration']->id,
        'tenant_id' => $workspace['tenant']->id,
        'snapshot_uuid' => (string) Str::uuid(),
        'schema_version' => '1.1',
        'addon_version' => '1.2.1',
        'status' => 'analyzed',
        'collected_at' => now(),
        'received_at' => now(),
        'payload' => ['system' => []],
        'payload_sha256' => hash('sha256', 'gate-b2'),
    ]);
    $second = createCriticalFindingForRun($secondRun, $workspace['tenant']->id, $fingerprint);

    app(FindingContinuityService::class)->supersedePriorOpenCopies($second);
    app(CriticalFindingAlertGate::class)->maybeRaise($second->fresh());

    Event::assertNotDispatched(CriticalFindingRaised::class);
    expect($first->fresh()->merged_into_finding_id)->toBe($second->id);
});

it('re-raises when a previously cleared critical issue returns', function () {
    Event::fake([CriticalFindingRaised::class]);
    $workspace = createCriticalAlertGateWorkspace();
    $fingerprint = hash('sha256', 'cron-fingerprint-return');

    $firstRun = DiagnosticRun::create([
        'integration_id' => $workspace['integration']->id,
        'tenant_id' => $workspace['tenant']->id,
        'snapshot_uuid' => (string) Str::uuid(),
        'schema_version' => '1.1',
        'addon_version' => '1.2.1',
        'status' => 'analyzed',
        'collected_at' => now()->subHour(),
        'received_at' => now()->subHour(),
        'payload' => ['system' => []],
        'payload_sha256' => hash('sha256', 'gate-c1'),
    ]);
    $first = createCriticalFindingForRun($firstRun, $workspace['tenant']->id, $fingerprint);
    $first->forceFill([
        'status' => DiagnosticFinding::STATUS_RESOLVED,
        'resolved_at' => now()->subMinutes(30),
        'status_note' => 'Cleared on latest analyzed scan.',
        'merged_into_finding_id' => null,
    ])->save();

    $secondRun = DiagnosticRun::create([
        'integration_id' => $workspace['integration']->id,
        'tenant_id' => $workspace['tenant']->id,
        'snapshot_uuid' => (string) Str::uuid(),
        'schema_version' => '1.1',
        'addon_version' => '1.2.1',
        'status' => 'analyzed',
        'collected_at' => now(),
        'received_at' => now(),
        'payload' => ['system' => []],
        'payload_sha256' => hash('sha256', 'gate-c2'),
    ]);
    $second = createCriticalFindingForRun($secondRun, $workspace['tenant']->id, $fingerprint);

    app(CriticalFindingAlertGate::class)->maybeRaise($second);

    Event::assertDispatched(CriticalFindingRaised::class, fn (CriticalFindingRaised $event): bool => $event->findingId === $second->id);
});
