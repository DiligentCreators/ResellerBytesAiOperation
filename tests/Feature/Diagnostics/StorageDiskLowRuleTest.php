<?php

use App\Models\DiagnosticFinding;
use App\Models\DiagnosticRun;
use App\Models\User;
use App\Models\WhmcsIntegration;
use App\Services\Diagnostics\DeterministicFindingDetector;
use App\Services\Diagnostics\Rules\StorageDiskLowRule;
use Illuminate\Support\Str;

function diskRuleIntegration(): WhmcsIntegration
{
    return WhmcsIntegration::create([
        'owner_user_id' => User::factory()->create()->id,
        'name' => 'Disk rule install',
        'status' => 'active',
        'secret' => bin2hex(random_bytes(32)),
        'secret_version' => 1,
        'addon_version' => '1.2.5',
    ]);
}

/**
 * @param  array<string, mixed>  $host
 */
function diskRuleRun(WhmcsIntegration $integration, array $host): DiagnosticRun
{
    return DiagnosticRun::create([
        'integration_id' => $integration->id,
        'tenant_id' => $integration->tenant_id,
        'snapshot_uuid' => (string) Str::uuid(),
        'schema_version' => '1.1',
        'addon_version' => $integration->addon_version ?? '1.2.5',
        'status' => 'received',
        'collected_at' => now(),
        'received_at' => now(),
        'payload' => [
            'system' => ['whmcs_version' => '8.13.7', 'web_php_version' => '8.2.28'],
            'host' => $host,
        ],
        'payload_sha256' => hash('sha256', (string) Str::uuid()),
    ]);
}

it('raises critical storage.disk_low for dedicated low disk', function () {
    $integration = diskRuleIntegration();
    $rule = app(StorageDiskLowRule::class);

    $issue = $rule->detect([
        'host' => [
            'disk_free_percent' => 8.5,
            'disk_free_bytes' => 900_000_000,
            'disk_total_bytes' => 10_588_235_294,
            'disk_scope' => 'dedicated',
        ],
    ], $integration);

    expect($issue)->not->toBeNull()
        ->and($issue?->key)->toBe('storage.disk_low')
        ->and($issue?->severity)->toBe('critical')
        ->and($issue?->summary)->toBeNull()
        ->and($issue?->evidence['host.disk_scope'])->toBe('dedicated');
});

it('skips shared_volume when absolute free bytes remain large', function () {
    $integration = diskRuleIntegration();
    $rule = app(StorageDiskLowRule::class);

    $issue = $rule->detect([
        'host' => [
            'disk_free_percent' => 2.82,
            'disk_free_bytes' => 268_000_000_000,
            'disk_total_bytes' => 9_500_000_000_000,
            'disk_scope' => 'shared_volume',
        ],
    ], $integration);

    expect($issue)->toBeNull();
});

it('raises warning for shared_volume when absolute free is also low', function () {
    $integration = diskRuleIntegration();
    $rule = app(StorageDiskLowRule::class);

    $issue = $rule->detect([
        'host' => [
            'disk_free_percent' => 1.0,
            'disk_free_bytes' => 5_000_000_000,
            'disk_total_bytes' => 500_000_000_000,
            'disk_scope' => 'shared_volume',
        ],
    ], $integration);

    expect($issue)->not->toBeNull()
        ->and($issue?->severity)->toBe('warning')
        ->and($issue?->summary)->toContain('shared')
        ->and($issue?->evidence['assessment'])->toBe('shared_volume_host_disk');
});

it('treats unknown scope with a very large total as shared-like', function () {
    $integration = diskRuleIntegration();
    $rule = app(StorageDiskLowRule::class);

    $issue = $rule->detect([
        'host' => [
            'disk_free_percent' => 2.82,
            'disk_free_bytes' => 268_000_000_000,
            'disk_total_bytes' => 9_500_000_000_000,
            'disk_scope' => 'unknown',
        ],
    ], $integration);

    expect($issue)->toBeNull();
});

it('does not raise critical when absolute free bytes exceed the platform threshold', function () {
    $integration = diskRuleIntegration();
    $rule = app(StorageDiskLowRule::class);

    $issue = $rule->detect([
        'host' => [
            'disk_free_percent' => 10.0,
            'disk_free_bytes' => 40_000_000_000,
            'disk_total_bytes' => 400_000_000_000,
            'disk_scope' => 'dedicated',
        ],
    ], $integration);

    expect($issue)->not->toBeNull()
        ->and($issue?->severity)->toBe('warning')
        ->and($issue?->evidence['assessment'])->toBe('large_absolute_free')
        ->and($issue?->summary)->toContain('absolute free');
});

it('still fires critical for old payloads without scope when free bytes are truly low', function () {
    $integration = diskRuleIntegration();
    $rule = app(StorageDiskLowRule::class);

    $issue = $rule->detect([
        'host' => [
            'disk_free_percent' => 8.5,
            'disk_free_bytes' => 900_000_000,
        ],
    ], $integration);

    expect($issue)->not->toBeNull()
        ->and($issue?->severity)->toBe('critical')
        ->and($issue?->evidence['host.disk_scope'])->toBe('unknown');
});

it('estimates a huge shared volume from old free percent and bytes without total or scope', function () {
    $integration = diskRuleIntegration();
    $rule = app(StorageDiskLowRule::class);

    // ~2.82% of ~9.5 TB ≈ 268 GB free — classic shared-hosting false critical.
    $issue = $rule->detect([
        'host' => [
            'disk_free_percent' => 2.82,
            'disk_free_bytes' => 268_000_000_000,
        ],
    ], $integration);

    expect($issue)->toBeNull();
});

it('resolves a prior critical disk finding when the next scan skips a shared volume', function () {
    $integration = diskRuleIntegration();
    $detector = app(DeterministicFindingDetector::class);

    $criticalRun = diskRuleRun($integration, [
        'disk_free_percent' => 8.5,
        'disk_free_bytes' => 900_000_000,
        'disk_total_bytes' => 10_588_235_294,
        'disk_scope' => 'dedicated',
    ]);
    $detector->detect($criticalRun);

    $open = DiagnosticFinding::query()
        ->where('issue_key', 'storage.disk_low')
        ->where('status', DiagnosticFinding::STATUS_OPEN)
        ->sole();
    expect($open->severity)->toBe('critical');

    $sharedRun = diskRuleRun($integration, [
        'disk_free_percent' => 2.82,
        'disk_free_bytes' => 268_000_000_000,
        'disk_total_bytes' => 9_500_000_000_000,
        'disk_scope' => 'shared_volume',
    ]);
    $sharedRun->forceFill(['received_at' => now()->addMinute()])->save();
    $detector->detect($sharedRun);

    expect($open->fresh()->status)->toBe(DiagnosticFinding::STATUS_RESOLVED)
        ->and(
            DiagnosticFinding::query()
                ->where('diagnostic_run_id', $sharedRun->id)
                ->where('issue_key', 'storage.disk_low')
                ->exists()
        )->toBeFalse();
});
