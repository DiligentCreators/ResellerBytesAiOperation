<?php

use App\Jobs\AnalyzeDiagnosticRun;
use App\Models\DiagnosticFinding;
use App\Models\DiagnosticRecommendation;
use App\Models\DiagnosticRun;
use App\Models\User;
use App\Models\WhmcsIntegration;
use App\Services\Diagnostics\AiBudgetService;
use App\Services\Diagnostics\UnchangedPayloadAnalysisGate;
use App\Services\Diagnostics\WhmcsDiagnosticAnalyzer;
use Illuminate\Support\Str;

it('skips billable AI analysis when the redacted payload matches the previous analyzed run', function () {
    $integration = WhmcsIntegration::create([
        'owner_user_id' => User::factory()->create()->id,
        'name' => 'Unchanged payload skip',
        'status' => 'active',
        'secret' => bin2hex(random_bytes(32)),
        'secret_version' => 1,
    ]);

    $payload = [
        'system' => ['whmcs_version' => '8.13.7'],
        'warnings' => [['code' => 'configuration_file_writable', 'severity' => 'warning']],
    ];

    $previous = DiagnosticRun::create([
        'integration_id' => $integration->id,
        'snapshot_uuid' => (string) Str::uuid(),
        'schema_version' => '1.1',
        'addon_version' => '1.2.1',
        'status' => 'analyzed',
        'collected_at' => now()->subMinutes(10),
        'received_at' => now()->subMinutes(10),
        'payload' => $payload,
        'payload_sha256' => hash('sha256', 'prev-body'),
        'analysis_summary' => 'Writable configuration observed.',
        'analysis_model' => 'test-model',
        'analysis_prompt_version' => 'v-test',
        'analysis_completed_at' => now()->subMinutes(9),
        'analysis_attempts' => 1,
    ]);

    $priorFinding = DiagnosticFinding::create([
        'diagnostic_run_id' => $previous->id,
        'fingerprint' => hash('sha256', 'ai-writable'),
        'issue_key' => null,
        'source' => DiagnosticFinding::SOURCE_AI,
        'category' => 'security',
        'severity' => 'warning',
        'title' => 'Configuration file is writable',
        'summary' => 'The PHP runtime can write to the configuration file.',
        'evidence' => ['warnings.0.code' => 'configuration_file_writable'],
        'confidence' => 0.98,
        'status' => DiagnosticFinding::STATUS_OPEN,
    ]);

    DiagnosticRecommendation::create([
        'diagnostic_finding_id' => $priorFinding->id,
        'recommendation' => 'Inspect owner and permissions before making a change.',
        'rationale' => 'Avoid locking out WHMCS updates.',
        'risk_level' => 'medium',
        'requires_manual_action' => true,
    ]);

    $run = DiagnosticRun::create([
        'integration_id' => $integration->id,
        'snapshot_uuid' => (string) Str::uuid(),
        'schema_version' => '1.1',
        'addon_version' => '1.2.1',
        'status' => 'queued',
        'collected_at' => now(),
        'received_at' => now(),
        'payload' => $payload,
        'payload_sha256' => hash('sha256', 'next-body'),
        'analysis_attempts' => 0,
    ]);

    $analyzer = Mockery::mock(WhmcsDiagnosticAnalyzer::class);
    $analyzer->shouldNotReceive('analyze');
    $budget = Mockery::mock(AiBudgetService::class);
    $budget->shouldNotReceive('reserve');

    (new AnalyzeDiagnosticRun($run->id, (int) $integration->owner_user_id))->handle($analyzer, $budget);

    $fresh = $run->fresh();
    expect($fresh->status)->toBe(UnchangedPayloadAnalysisGate::SKIP_STATUS)
        ->and($fresh->analysis_summary)->toBe('Writable configuration observed.')
        ->and($fresh->analysis_attempts)->toBe(1)
        ->and($fresh->analysis_model)->toBe('test-model');

    $reused = DiagnosticFinding::query()
        ->where('diagnostic_run_id', $run->id)
        ->where('source', DiagnosticFinding::SOURCE_AI)
        ->with('recommendations')
        ->sole();

    expect($reused->fingerprint)->toBe($priorFinding->fingerprint)
        ->and($reused->recommendations)->toHaveCount(1);
});

it('still runs AI when the redacted payload changed', function () {
    $priceCards = config('ai_budget.price_cards');
    $priceCards['gpt-5.6-sol']['valid_until'] = '2099-12-31T23:59:59Z';
    config()->set('ai_budget.price_cards', $priceCards);

    $integration = WhmcsIntegration::create([
        'owner_user_id' => User::factory()->create()->id,
        'name' => 'Changed payload analysis',
        'status' => 'active',
        'secret' => bin2hex(random_bytes(32)),
        'secret_version' => 1,
    ]);

    DiagnosticRun::create([
        'integration_id' => $integration->id,
        'snapshot_uuid' => (string) Str::uuid(),
        'schema_version' => '1.1',
        'addon_version' => '1.2.1',
        'status' => 'analyzed',
        'collected_at' => now()->subMinutes(10),
        'received_at' => now()->subMinutes(10),
        'payload' => ['system' => ['whmcs_version' => '8.13.7']],
        'payload_sha256' => hash('sha256', 'prev-changed'),
        'analysis_summary' => 'Prior summary',
        'analysis_completed_at' => now()->subMinutes(9),
        'analysis_attempts' => 1,
    ]);

    $run = DiagnosticRun::create([
        'integration_id' => $integration->id,
        'snapshot_uuid' => (string) Str::uuid(),
        'schema_version' => '1.1',
        'addon_version' => '1.2.1',
        'status' => 'queued',
        'collected_at' => now(),
        'received_at' => now(),
        'payload' => ['system' => ['whmcs_version' => '8.13.8']],
        'payload_sha256' => hash('sha256', 'next-changed'),
        'analysis_attempts' => 0,
    ]);

    $analyzer = Mockery::mock(WhmcsDiagnosticAnalyzer::class);
    $analyzer->shouldReceive('analyze')->once()->with(
        Mockery::on(fn ($model) => $model->is($run)),
        Mockery::on(fn ($callback) => is_callable($callback)),
        Mockery::on(fn ($callback) => is_callable($callback)),
    )->andReturnUsing(function ($model, $beforeSubmit, $afterResponse) {
        $beforeSubmit();
        $afterResponse(['id' => 'resp_changed'], [
            'input_tokens' => 10,
            'cached_input_tokens' => 0,
            'output_tokens' => 5,
            'total_tokens' => 15,
        ]);

        return [
            'summary' => 'Version changed.',
            'no_findings_reason' => 'no_evidence_backed_findings',
            'findings' => [],
            'response_id' => 'resp_changed',
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'total_tokens' => 15],
        ];
    });

    (new AnalyzeDiagnosticRun($run->id, (int) $integration->owner_user_id))->handle($analyzer, app(AiBudgetService::class));

    expect($run->fresh()->status)->toBe('analyzed');
});
