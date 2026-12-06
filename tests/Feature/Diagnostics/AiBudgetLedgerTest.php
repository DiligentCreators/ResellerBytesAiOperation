<?php

use App\Models\AiBudgetPeriod;
use App\Models\AiTenantBudgetPeriod;
use App\Models\AiUsageAttempt;
use App\Models\AuditEvent;
use App\Models\DiagnosticRun;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Models\WhmcsIntegration;
use App\Services\Audit\AuditEventWriter;
use App\Services\Diagnostics\AiBudgetService;
use App\Services\Diagnostics\WhmcsDiagnosticAnalyzer;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

function makeBudgetDiagnosticRun(int $attempts = 1, ?Tenant $tenant = null): DiagnosticRun
{
    $integration = WhmcsIntegration::create([
        'tenant_id' => $tenant?->id,
        'name' => 'AI budget ledger test',
        'status' => 'active',
        'secret' => bin2hex(random_bytes(32)),
        'secret_version' => 1,
    ]);

    return DiagnosticRun::create([
        'integration_id' => $integration->id,
        'tenant_id' => $tenant?->id,
        'snapshot_uuid' => (string) Str::uuid(),
        'schema_version' => '1.0',
        'addon_version' => '1.0.0',
        'status' => 'analyzing',
        'analysis_started_at' => now(),
        'analysis_attempts' => $attempts,
        'collected_at' => now(),
        'received_at' => now(),
        'payload' => ['system' => ['whmcs_version' => '8.13.7']],
        'payload_sha256' => str_repeat('f', 64),
    ]);
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-12T12:00:00Z'));
    config()->set('ai_budget.daily_limit_micro_usd', 100_000_000);
    config()->set('ai_budget.monthly_limit_micro_usd', 1_000_000_000);
    config()->set('ai_budget.tenant_daily_limit_micro_usd', 5_000_000);
    config()->set('ai_budget.tenant_monthly_limit_micro_usd', 50_000_000);
    config()->set('ai_budget.max_input_bytes', 65_536);
    config()->set('ai_budget.max_output_tokens', 3_000);
    $priceCards = config('ai_budget.price_cards');
    $priceCards['gpt-5.6-sol']['valid_until'] = '2099-12-31T23:59:59Z';
    config()->set('ai_budget.price_cards', $priceCards);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('reserves both UTC budgets and settles provider usage idempotently', function () {
    $run = makeBudgetDiagnosticRun();
    $service = app(AiBudgetService::class);
    $attempt = $service->reserve($run, 'gpt-5.6-sol', '2026-11-12.1');

    expect($attempt->status)->toBe('reserved')
        ->and($attempt->reserved_micro_usd)->toBe(104_495);

    $service->markSubmitted($attempt);
    $service->settle($attempt, [
        'input_tokens' => 1_000,
        'cached_input_tokens' => 0,
        'output_tokens' => 500,
        'total_tokens' => 1_500,
    ], 'resp_budget_test_1');

    $service->settle($attempt, [
        'input_tokens' => 1_000,
        'cached_input_tokens' => 0,
        'output_tokens' => 500,
        'total_tokens' => 1_500,
    ], 'resp_budget_test_1');

    expect($attempt->fresh()->status)->toBe('settled')
        ->and($attempt->fresh()->settled_micro_usd)->toBe(20_000)
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->reserved_micro_usd)->toBe(0)
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->committed_micro_usd)->toBe(20_000)
        ->and(AiBudgetPeriod::query()->where('period_type', 'monthly')->sole()->committed_micro_usd)->toBe(20_000);
});

it('blocks a reservation when either UTC budget has insufficient capacity', function () {
    config()->set('ai_budget.daily_limit_micro_usd', 100_000);
    $run = makeBudgetDiagnosticRun();

    expect(fn () => app(AiBudgetService::class)->reserve($run, 'gpt-5.6-sol', '2026-11-12.1'))
        ->toThrow(RuntimeException::class, 'budget_exhausted');

    expect(AiUsageAttempt::query()->count())->toBe(0)
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->limit_micro_usd)->toBe(100_000)
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->reserved_micro_usd)->toBe(0)
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->committed_micro_usd)->toBe(0);
});

it('releases a reservation only when the provider request was not submitted', function () {
    $run = makeBudgetDiagnosticRun();
    $service = app(AiBudgetService::class);
    $attempt = $service->reserve($run, 'gpt-5.6-sol', '2026-11-12.1');

    $service->releaseBeforeSubmit($attempt, 'local_request_validation_failed');

    expect($attempt->fresh()->status)->toBe('released')
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->reserved_micro_usd)->toBe(0);
});

it('rejects settlement when a budget period no longer holds the full reservation', function () {
    $run = makeBudgetDiagnosticRun();
    $service = app(AiBudgetService::class);
    $attempt = $service->reserve($run, 'gpt-5.6-sol', '2026-11-12.1');
    $service->markSubmitted($attempt);

    AiBudgetPeriod::query()
        ->where('period_type', 'daily')
        ->update(['reserved_micro_usd' => 0]);

    expect(fn () => $service->settle($attempt, [
        'input_tokens' => 1_000,
        'cached_input_tokens' => 0,
        'output_tokens' => 500,
        'total_tokens' => 1_500,
    ], 'resp_budget_invariant_test'))
        ->toThrow(RuntimeException::class, 'budget_reservation_invariant_failed');

    expect($attempt->fresh()->status)->toBe('submitted')
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->committed_micro_usd)->toBe(0)
        ->and(AiBudgetPeriod::query()->where('period_type', 'monthly')->sole()->reserved_micro_usd)->toBe($attempt->reserved_micro_usd)
        ->and(AiBudgetPeriod::query()->where('period_type', 'monthly')->sole()->committed_micro_usd)->toBe(0);
});

it('keeps an ambiguous submitted reservation and blocks a second billable attempt', function () {
    $run = makeBudgetDiagnosticRun();
    $service = app(AiBudgetService::class);
    $attempt = $service->reserve($run, 'gpt-5.6-sol', '2026-11-12.1');

    $service->markSubmitted($attempt);
    $service->markAmbiguous($attempt, 'provider_timeout_after_submit');
    $run->forceFill(['analysis_attempts' => 2])->save();

    expect($attempt->fresh()->status)->toBe('ambiguous')
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->reserved_micro_usd)->toBe(104_495)
        ->and(fn () => $service->reserve($run->fresh(), 'gpt-5.6-sol', '2026-11-12.1'))
        ->toThrow(RuntimeException::class, 'budget_attempt_unresolved');
});

it('releases an ambiguous reservation only through audited no-charge reconciliation', function () {
    $run = makeBudgetDiagnosticRun();
    $service = app(AiBudgetService::class);
    $attempt = $service->reserve($run, 'gpt-5.6-sol', '2026-11-12.1');
    $service->markSubmitted($attempt);
    $service->markAmbiguous($attempt, 'provider_timeout_after_submit');

    $operator = User::factory()->create();
    $approver = User::factory()->create();
    $service->reconcileConfirmedNoCharge(
        $attempt,
        (string) $operator->getKey(),
        (string) $approver->getKey(),
        'provider-console-case-123',
        'Verified provider request history shows no accepted request and no charge.',
    );

    expect($attempt->fresh()->status)->toBe('released')
        ->and($attempt->fresh()->failure_code)->toBe('reconciled_not_charged')
        ->and($attempt->fresh()->reconciled_by)->toBe((string) $operator->getKey())
        ->and($attempt->fresh()->reconciliation_approved_by)->toBe((string) $approver->getKey())
        ->and($attempt->fresh()->reconciliation_approved_at)->not->toBeNull()
        ->and($attempt->fresh()->reconciled_at)->not->toBeNull()
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->reserved_micro_usd)->toBe(0)
        ->and(AiBudgetPeriod::query()->where('period_type', 'monthly')->sole()->reserved_micro_usd)->toBe(0)
        ->and(AuditEvent::query()->where('event_type', 'ai_usage_attempt.reconciled_not_charged')->value('tenant_id'))->toBe($run->tenant_id)
        ->and(AuditEvent::query()->where('event_type', 'ai_usage_attempt.reconciled_not_charged')->count())->toBe(1)
        ->and(AuditEvent::query()->where('event_type', 'ai_usage_attempt.reconciliation_approved')->sole()->actor_id)->toBe((string) $approver->getKey());

    expect(fn () => $service->reconcileConfirmedNoCharge(
        $attempt->fresh(),
        (string) $operator->getKey(),
        (string) $approver->getKey(),
        'provider-console-case-123',
        'Repeated reconciliation must be rejected as the attempt is no longer ambiguous.',
    ))->toThrow(RuntimeException::class, 'budget_attempt_not_reconcilable');

    expect(AuditEvent::query()->where('event_type', 'ai_usage_attempt.reconciled_not_charged')->count())->toBe(1);
});

it('rolls back an ambiguous reservation release when the audit insert fails', function () {
    $run = makeBudgetDiagnosticRun();
    $service = app(AiBudgetService::class);
    $attempt = $service->reserve($run, 'gpt-5.6-sol', '2026-11-12.1');
    $service->markSubmitted($attempt);
    $service->markAmbiguous($attempt, 'provider_timeout_after_submit');
    $operator = User::factory()->create();
    $approver = User::factory()->create();

    $writer = Mockery::mock(AuditEventWriter::class);
    $writer->shouldReceive('append')
        ->once()
        ->andThrow(new RuntimeException('audit_insert_rejected'));
    app()->instance(AuditEventWriter::class, $writer);

    expect(fn () => $service->reconcileConfirmedNoCharge(
        $attempt,
        (string) $operator->getKey(),
        (string) $approver->getKey(),
        'provider-console-case-rollback',
        'Provider request history confirms no accepted request or charge.',
    ))->toThrow(RuntimeException::class, 'audit_insert_rejected');

    expect($attempt->fresh()->status)->toBe('ambiguous')
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->reserved_micro_usd)->toBe($attempt->reserved_micro_usd)
        ->and(AiBudgetPeriod::query()->where('period_type', 'monthly')->sole()->reserved_micro_usd)->toBe($attempt->reserved_micro_usd)
        ->and(AuditEvent::query()->where('event_type', 'ai_usage_attempt.reconciled_not_charged')->count())->toBe(0)
        ->and(AuditEvent::query()->where('event_type', 'ai_usage_attempt.reconciliation_approved')->count())->toBe(0);
});

it('records actual provider cost when usage exceeds the reserved ceiling', function () {
    $run = makeBudgetDiagnosticRun();
    $service = app(AiBudgetService::class);
    $attempt = $service->reserve($run, 'gpt-5.6-sol', '2026-11-12.1');

    $service->markSubmitted($attempt);
    $service->settle($attempt, [
        'input_tokens' => 65_536,
        'cached_input_tokens' => 0,
        'output_tokens' => 3_001,
        'total_tokens' => 68_537,
    ], 'resp_budget_overrun_1');

    expect($attempt->fresh()->settled_micro_usd)->toBe(417_710)
        ->and($attempt->fresh()->failure_code)->toBe('reservation_overrun')
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->committed_micro_usd)->toBe(417_710);
});

it('rejects malformed provider token counts and keeps the submitted reservation held', function (array $usage) {
    $run = makeBudgetDiagnosticRun();
    $service = app(AiBudgetService::class);
    $attempt = $service->reserve($run, 'gpt-5.6-sol', '2026-11-12.1');
    $service->markSubmitted($attempt);

    expect(fn () => $service->settle($attempt, $usage, 'resp_budget_invalid_usage'))
        ->toThrow(RuntimeException::class, 'budget_usage_invalid');

    expect($attempt->fresh()->status)->toBe('submitted')
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->reserved_micro_usd)
        ->toBe($attempt->reserved_micro_usd)
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->committed_micro_usd)
        ->toBe(0);
})->with([
    'negative input' => [['input_tokens' => -1, 'cached_input_tokens' => 0, 'output_tokens' => 1]],
    'fractional output' => [['input_tokens' => 1, 'cached_input_tokens' => 0, 'output_tokens' => 1.5]],
    'string token count' => [['input_tokens' => '100', 'cached_input_tokens' => 0, 'output_tokens' => 1]],
    'cached greater than input' => [['input_tokens' => 1, 'cached_input_tokens' => 2, 'output_tokens' => 1]],
]);

it('rejects provider usage whose integer cost arithmetic would overflow', function () {
    $run = makeBudgetDiagnosticRun();
    $service = app(AiBudgetService::class);
    $attempt = $service->reserve($run, 'gpt-5.6-sol', '2026-11-12.1');
    $service->markSubmitted($attempt);

    expect(fn () => $service->settle($attempt, [
        'input_tokens' => PHP_INT_MAX,
        'cached_input_tokens' => 0,
        'output_tokens' => 0,
    ], 'resp_budget_overflow'))
        ->toThrow(RuntimeException::class, 'budget_usage_invalid');

    expect($attempt->fresh()->status)->toBe('submitted')
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->reserved_micro_usd)
        ->toBe($attempt->reserved_micro_usd);
});

it('settles an old attempt using its stored price rates after the price card expires', function () {
    $run = makeBudgetDiagnosticRun();
    $service = app(AiBudgetService::class);
    $attempt = $service->reserve($run, 'gpt-5.6-sol', '2026-11-12.1');

    $service->markSubmitted($attempt);
    $priceCards = config('ai_budget.price_cards');
    $priceCards['gpt-5.6-sol']['valid_until'] = '2026-11-11T23:59:59Z';
    config()->set('ai_budget.price_cards', $priceCards);

    $service->settle($attempt, [
        'input_tokens' => 1_000,
        'cached_input_tokens' => 0,
        'output_tokens' => 500,
        'total_tokens' => 1_500,
    ], 'resp_budget_expired_card_1');

    expect($attempt->fresh()->status)->toBe('settled')
        ->and($attempt->fresh()->settled_micro_usd)->toBe(20_000);
});

it('refuses to reserve against an expired model price card', function () {
    $priceCards = config('ai_budget.price_cards');
    $priceCards['gpt-5.6-sol']['valid_until'] = '2026-11-11T23:59:59Z';
    config()->set('ai_budget.price_cards', $priceCards);
    $run = makeBudgetDiagnosticRun();

    expect(fn () => app(AiBudgetService::class)->reserve($run, 'gpt-5.6-sol', '2026-11-12.1'))
        ->toThrow(RuntimeException::class, 'budget_price_card_expired');
});

it('enforces tenant daily and monthly budgets while retaining the platform-wide caps', function () {
    config()->set('ai_budget.tenant_daily_limit_micro_usd', 500_000);
    config()->set('ai_budget.tenant_monthly_limit_micro_usd', 600_000);
    $tenantA = Tenant::create(['name' => 'Budget Tenant A', 'slug' => 'budget-tenant-a', 'status' => Tenant::STATUS_ACTIVE]);
    $tenantB = Tenant::create(['name' => 'Budget Tenant B', 'slug' => 'budget-tenant-b', 'status' => Tenant::STATUS_ACTIVE]);
    $runA = makeBudgetDiagnosticRun(1, $tenantA);
    $runB = makeBudgetDiagnosticRun(1, $tenantB);
    $service = app(AiBudgetService::class);

    $attemptA = $service->reserve($runA, 'gpt-5.6-sol', '2026-11-12.1');
    $attemptB = $service->reserve($runB, 'gpt-5.6-sol', '2026-11-12.1');

    expect($attemptA->tenant_id)->toBe($tenantA->id)
        ->and($attemptB->tenant_id)->toBe($tenantB->id)
        ->and(AiTenantBudgetPeriod::query()->where('tenant_id', $tenantA->id)->where('period_type', 'daily')->sole()->reserved_micro_usd)->toBe(104_495)
        ->and(AiTenantBudgetPeriod::query()->where('tenant_id', $tenantB->id)->where('period_type', 'daily')->sole()->reserved_micro_usd)->toBe(104_495)
        ->and(AiBudgetPeriod::query()->where('period_type', 'daily')->sole()->reserved_micro_usd)->toBe(208_990);

    $service->markSubmitted($attemptA);
    $service->settle($attemptA, ['input_tokens' => 1_000, 'cached_input_tokens' => 0, 'output_tokens' => 500], 'resp_tenant_budget_a');

    expect(AiTenantBudgetPeriod::query()->where('tenant_id', $tenantA->id)->where('period_type', 'daily')->sole()->reserved_micro_usd)->toBe(0)
        ->and(AiTenantBudgetPeriod::query()->where('tenant_id', $tenantA->id)->where('period_type', 'daily')->sole()->committed_micro_usd)->toBe(20_000)
        ->and(AiTenantBudgetPeriod::query()->where('tenant_id', $tenantB->id)->where('period_type', 'daily')->sole()->reserved_micro_usd)->toBe(104_495);
});

it('rejects a tenant budget overrun without consuming platform or tenant capacity', function () {
    config()->set('ai_budget.tenant_daily_limit_micro_usd', 100_000);
    config()->set('ai_budget.tenant_monthly_limit_micro_usd', 500_000);
    $tenant = Tenant::create(['name' => 'Budget Limited Tenant', 'slug' => 'budget-limited-tenant', 'status' => Tenant::STATUS_ACTIVE]);
    $run = makeBudgetDiagnosticRun(1, $tenant);

    expect(fn () => app(AiBudgetService::class)->reserve($run, 'gpt-5.6-sol', '2026-11-12.1'))
        ->toThrow(RuntimeException::class, 'budget_tenant_exhausted');

    expect(AiUsageAttempt::query()->count())->toBe(0)
        ->and(AiBudgetPeriod::query()->sum('reserved_micro_usd'))->toBe(0)
        ->and(AiBudgetPeriod::query()->sum('committed_micro_usd'))->toBe(0)
        ->and(AiTenantBudgetPeriod::query()->where('tenant_id', $tenant->id)->where('period_type', 'daily')->sole()->limit_micro_usd)->toBe(100_000)
        ->and(AiTenantBudgetPeriod::query()->sum('reserved_micro_usd'))->toBe(0)
        ->and(AiTenantBudgetPeriod::query()->sum('committed_micro_usd'))->toBe(0);
});

it('does not reserve budget for a suspended tenant', function () {
    $tenant = Tenant::create(['name' => 'Suspended Budget Tenant', 'slug' => 'suspended-budget-tenant', 'status' => Tenant::STATUS_SUSPENDED]);
    $run = makeBudgetDiagnosticRun(1, $tenant);

    expect(fn () => app(AiBudgetService::class)->reserve($run, 'gpt-5.6-sol', '2026-11-12.1'))
        ->toThrow(RuntimeException::class, 'budget_tenant_inactive');

    expect(AiUsageAttempt::query()->count())->toBe(0)
        ->and(AiBudgetPeriod::query()->count())->toBe(0)
        ->and(AiTenantBudgetPeriod::query()->count())->toBe(0);
});

it('releases tenant reservations with the same two-person audited reconciliation', function () {
    $tenant = Tenant::create(['name' => 'Reconciliation Budget Tenant', 'slug' => 'reconciliation-budget-tenant', 'status' => Tenant::STATUS_ACTIVE]);
    $run = makeBudgetDiagnosticRun(1, $tenant);
    $service = app(AiBudgetService::class);
    $attempt = $service->reserve($run, 'gpt-5.6-sol', '2026-11-12.1');
    $service->markSubmitted($attempt);
    $service->markAmbiguous($attempt, 'provider_timeout_after_submit');
    $operator = User::factory()->create();
    $approver = User::factory()->create();

    $service->reconcileConfirmedNoCharge($attempt, (string) $operator->id, (string) $approver->id, 'tenant-budget-case-1', 'Verified no provider charge.');

    expect(AiTenantBudgetPeriod::query()->where('tenant_id', $tenant->id)->where('period_type', 'daily')->sole()->reserved_micro_usd)->toBe(0)
        ->and(AiTenantBudgetPeriod::query()->where('tenant_id', $tenant->id)->where('period_type', 'monthly')->sole()->reserved_micro_usd)->toBe(0);
});

it('keeps tenant attribution immutable on an AI usage attempt', function () {
    $tenantA = Tenant::create(['name' => 'Immutable Tenant A', 'slug' => 'immutable-tenant-a', 'status' => Tenant::STATUS_ACTIVE]);
    $tenantB = Tenant::create(['name' => 'Immutable Tenant B', 'slug' => 'immutable-tenant-b', 'status' => Tenant::STATUS_ACTIVE]);
    $attempt = app(AiBudgetService::class)->reserve(makeBudgetDiagnosticRun(1, $tenantA), 'gpt-5.6-sol', '2026-11-12.1');

    expect(fn () => $attempt->update(['tenant_id' => $tenantB->id]))
        ->toThrow(LogicException::class, 'tenant attribution is immutable');

    expect($attempt->fresh()->tenant_id)->toBe($tenantA->id);
});

it('prevents integration tenant remapping after diagnostic history is captured', function () {
    $tenantA = Tenant::create(['name' => 'Captured Billing Tenant A', 'slug' => 'captured-billing-tenant-a', 'status' => Tenant::STATUS_ACTIVE]);
    $tenantB = Tenant::create(['name' => 'Captured Billing Tenant B', 'slug' => 'captured-billing-tenant-b', 'status' => Tenant::STATUS_ACTIVE]);
    $run = makeBudgetDiagnosticRun(1, $tenantA);
    $attempt = app(AiBudgetService::class)->reserve($run, 'gpt-5.6-sol', '2026-11-12.1');

    expect(fn () => DB::transaction(fn () => $run->integration->forceFill(['tenant_id' => $tenantB->id])->save()))
        ->toThrow(QueryException::class);
    $run->integration->refresh();
    $service = app(AiBudgetService::class);
    $service->markSubmitted($attempt);
    $service->settle($attempt, ['input_tokens' => 1_000, 'cached_input_tokens' => 0, 'output_tokens' => 500], 'resp_captured_tenant');

    expect(AiTenantBudgetPeriod::query()->where('tenant_id', $tenantA->id)->where('period_type', 'daily')->sole()->committed_micro_usd)->toBe(20_000)
        ->and(AiTenantBudgetPeriod::query()->where('tenant_id', $tenantB->id)->count())->toBe(0)
        ->and($attempt->fresh()->tenant_id)->toBe($tenantA->id);
});

function attachActiveBudgetPlan(Tenant $tenant, string $planCode): Plan
{
    $plan = Plan::factory()->create([
        'code' => $planCode,
        'name' => ucfirst($planCode),
    ]);

    TenantSubscription::query()->create([
        'tenant_id' => $tenant->id,
        'plan_id' => $plan->id,
        'plan_code' => $plan->code,
        'billing_mode' => 'automated',
        'status' => 'active',
        'currency' => 'USD',
        'unit_amount_minor' => $plan->price_monthly_minor ?? 1000,
        'charge_period' => 'monthly',
        'entitlements' => $plan->entitlements ?? [],
        'cancel_at_period_end' => false,
        'current_period_starts_at' => CarbonImmutable::now('UTC')->subDay(),
        'current_period_ends_at' => CarbonImmutable::now('UTC')->addMonth(),
    ]);

    return $plan;
}

it('uses each plan monthly AI spend cap for the tenant monthly limit and blocks an over-cap reservation', function (string $planCode, int $monthlyCap) {
    config()->set('ai_budget.tenant_daily_limit_micro_usd', 50_000_000);
    config()->set('ai_budget.daily_limit_micro_usd', 50_000_000);
    config()->set('ai_budget.monthly_limit_micro_usd', 500_000_000);
    config()->set('ai_budget.tenant_monthly_limit_micro_usd', 50_000_000);

    $tenant = Tenant::create([
        'name' => "Plan Cap {$planCode}",
        'slug' => "plan-cap-{$planCode}",
        'status' => Tenant::STATUS_ACTIVE,
    ]);
    attachActiveBudgetPlan($tenant, $planCode);
    $service = app(AiBudgetService::class);

    $attempt = $service->reserve(makeBudgetDiagnosticRun(1, $tenant), 'gpt-5.6-sol', '2026-11-12.1');

    expect($attempt->reserved_micro_usd)->toBe(104_495)
        ->and(AiTenantBudgetPeriod::query()->where('tenant_id', $tenant->id)->where('period_type', 'monthly')->sole()->limit_micro_usd)
        ->toBe($monthlyCap);

    $service->releaseBeforeSubmit($attempt, 'plan_cap_setup_release');

    AiTenantBudgetPeriod::query()
        ->where('tenant_id', $tenant->id)
        ->where('period_type', 'monthly')
        ->update([
            'committed_micro_usd' => $monthlyCap - 1_000,
            'reserved_micro_usd' => 0,
        ]);

    expect(fn () => $service->reserve(makeBudgetDiagnosticRun(1, $tenant), 'gpt-5.6-sol', '2026-11-12.1'))
        ->toThrow(RuntimeException::class, 'budget_tenant_exhausted');
})->with([
    'starter' => ['starter', 5_000_000],
    'growth' => ['growth', 25_000_000],
    'business' => ['business', 100_000_000],
    'enterprise' => ['enterprise', 500_000_000],
]);

it('falls back to the default tenant monthly limit when the tenant has no active plan', function () {
    config()->set('ai_budget.tenant_daily_limit_micro_usd', 50_000_000);
    config()->set('ai_budget.tenant_monthly_limit_micro_usd', 1_000_000);
    config()->set('ai_budget.daily_limit_micro_usd', 50_000_000);
    config()->set('ai_budget.monthly_limit_micro_usd', 50_000_000);

    $tenant = Tenant::create([
        'name' => 'No Plan Budget Tenant',
        'slug' => 'no-plan-budget-tenant',
        'status' => Tenant::STATUS_ACTIVE,
    ]);
    $service = app(AiBudgetService::class);

    $attempt = $service->reserve(makeBudgetDiagnosticRun(1, $tenant), 'gpt-5.6-sol', '2026-11-12.1');

    expect(AiTenantBudgetPeriod::query()->where('tenant_id', $tenant->id)->where('period_type', 'monthly')->sole()->limit_micro_usd)
        ->toBe(1_000_000);

    $service->releaseBeforeSubmit($attempt, 'default_cap_setup_release');

    AiTenantBudgetPeriod::query()
        ->where('tenant_id', $tenant->id)
        ->where('period_type', 'monthly')
        ->update([
            'committed_micro_usd' => 999_000,
            'reserved_micro_usd' => 0,
        ]);

    expect(fn () => $service->reserve(makeBudgetDiagnosticRun(1, $tenant), 'gpt-5.6-sol', '2026-11-12.1'))
        ->toThrow(RuntimeException::class, 'budget_tenant_exhausted');
});

it('raises the tenant monthly limit when the plan upgrades mid-month without a configuration error', function () {
    config()->set('ai_budget.tenant_daily_limit_micro_usd', 50_000_000);
    config()->set('ai_budget.daily_limit_micro_usd', 50_000_000);
    config()->set('ai_budget.monthly_limit_micro_usd', 500_000_000);
    config()->set('ai_budget.tenant_monthly_limit_micro_usd', 50_000_000);

    $tenant = Tenant::create([
        'name' => 'Mid Month Upgrade Tenant',
        'slug' => 'mid-month-upgrade-tenant',
        'status' => Tenant::STATUS_ACTIVE,
    ]);
    $starter = attachActiveBudgetPlan($tenant, 'starter');
    $growth = Plan::factory()->create([
        'code' => 'growth',
        'name' => 'Growth',
    ]);
    $service = app(AiBudgetService::class);

    $first = $service->reserve(makeBudgetDiagnosticRun(1, $tenant), 'gpt-5.6-sol', '2026-11-12.1');

    expect(AiTenantBudgetPeriod::query()->where('tenant_id', $tenant->id)->where('period_type', 'monthly')->sole()->limit_micro_usd)
        ->toBe(5_000_000);

    $service->releaseBeforeSubmit($first, 'upgrade_setup_release');

    $current = TenantSubscription::query()
        ->where('tenant_id', $tenant->id)
        ->where('plan_id', $starter->id)
        ->where('status', 'active')
        ->sole();
    $current->forceFill([
        'status' => 'canceled',
        'canceled_at' => CarbonImmutable::now('UTC'),
    ])->save();

    TenantSubscription::query()->create([
        'tenant_id' => $tenant->id,
        'plan_id' => $growth->id,
        'plan_code' => $growth->code,
        'billing_mode' => 'automated',
        'status' => 'active',
        'currency' => 'USD',
        'unit_amount_minor' => $growth->price_monthly_minor ?? 1000,
        'charge_period' => 'monthly',
        'entitlements' => $growth->entitlements ?? [],
        'cancel_at_period_end' => false,
        'replaces_subscription_id' => $current->id,
        'current_period_starts_at' => CarbonImmutable::now('UTC')->subDay(),
        'current_period_ends_at' => CarbonImmutable::now('UTC')->addMonth(),
    ]);

    $second = $service->reserve(makeBudgetDiagnosticRun(1, $tenant), 'gpt-5.6-sol', '2026-11-12.1');

    expect($second->status)->toBe('reserved')
        ->and(AiTenantBudgetPeriod::query()->where('tenant_id', $tenant->id)->where('period_type', 'monthly')->sole()->limit_micro_usd)
        ->toBe(25_000_000)
        ->and(AiTenantBudgetPeriod::query()->where('tenant_id', $tenant->id)->where('period_type', 'monthly')->sole()->reserved_micro_usd)
        ->toBe(104_495);
});

it('ships platform AI budget defaults of one hundred million daily and one billion monthly micro-USD', function () {
    $source = file_get_contents(config_path('ai_budget.php'));

    expect($source)
        ->toMatch("/env\\('AI_DAILY_BUDGET_MICRO_USD',\\s*100_000_000\\)/")
        ->toMatch("/env\\('AI_MONTHLY_BUDGET_MICRO_USD',\\s*1_000_000_000\\)/")
        ->toMatch("/env\\('AI_TENANT_MONTHLY_BUDGET_MICRO_USD',\\s*\\\$tenantMonthlyFallbackMicroUsd\\)/");
});

it('uses each plan daily AI spend cap as monthly divided by ten and blocks an over-cap reservation', function (string $planCode, int $monthlyCap) {
    $dailyCap = intdiv($monthlyCap, 10);

    $tenant = Tenant::create([
        'name' => "Plan Daily Cap {$planCode}",
        'slug' => "plan-daily-cap-{$planCode}",
        'status' => Tenant::STATUS_ACTIVE,
    ]);
    attachActiveBudgetPlan($tenant, $planCode);
    $service = app(AiBudgetService::class);

    $attempt = $service->reserve(makeBudgetDiagnosticRun(1, $tenant), 'gpt-5.6-sol', '2026-11-12.1');

    expect(AiTenantBudgetPeriod::query()->where('tenant_id', $tenant->id)->where('period_type', 'daily')->sole()->limit_micro_usd)
        ->toBe($dailyCap)
        ->and($attempt->reserved_micro_usd)->toBe(104_495);

    $service->releaseBeforeSubmit($attempt, 'plan_daily_cap_setup_release');

    AiTenantBudgetPeriod::query()
        ->where('tenant_id', $tenant->id)
        ->where('period_type', 'daily')
        ->update([
            'committed_micro_usd' => $dailyCap - 1_000,
            'reserved_micro_usd' => 0,
        ]);

    expect(fn () => $service->reserve(makeBudgetDiagnosticRun(1, $tenant), 'gpt-5.6-sol', '2026-11-12.1'))
        ->toThrow(RuntimeException::class, 'budget_tenant_exhausted');
})->with([
    'starter' => ['starter', 5_000_000],
    'growth' => ['growth', 25_000_000],
    'business' => ['business', 100_000_000],
    'enterprise' => ['enterprise', 500_000_000],
]);

it('falls back to five million micro-USD daily when the tenant has no plan', function () {
    config()->set('ai_budget.tenant_monthly_limit_micro_usd', 50_000_000);
    config()->set('ai_budget.tenant_daily_limit_micro_usd', 5_000_000);

    $tenant = Tenant::create([
        'name' => 'No Plan Daily Cap Tenant',
        'slug' => 'no-plan-daily-cap-tenant',
        'status' => Tenant::STATUS_ACTIVE,
    ]);
    $service = app(AiBudgetService::class);

    $attempt = $service->reserve(makeBudgetDiagnosticRun(1, $tenant), 'gpt-5.6-sol', '2026-11-12.1');

    expect(AiTenantBudgetPeriod::query()->where('tenant_id', $tenant->id)->where('period_type', 'daily')->sole()->limit_micro_usd)
        ->toBe(5_000_000);

    $service->releaseBeforeSubmit($attempt, 'fallback_daily_setup_release');

    AiTenantBudgetPeriod::query()
        ->where('tenant_id', $tenant->id)
        ->where('period_type', 'daily')
        ->update([
            'committed_micro_usd' => 4_999_000,
            'reserved_micro_usd' => 0,
        ]);

    expect(fn () => $service->reserve(makeBudgetDiagnosticRun(1, $tenant), 'gpt-5.6-sol', '2026-11-12.1'))
        ->toThrow(RuntimeException::class, 'budget_tenant_exhausted');
});

it('updates platform daily and monthly limits mid-period while preserving spend and blocking when already over a lowered cap', function (string $periodType) {
    config()->set('ai_budget.daily_limit_micro_usd', 5_000_000);
    config()->set('ai_budget.monthly_limit_micro_usd', 50_000_000);

    $service = app(AiBudgetService::class);
    $attempt = $service->reserve(makeBudgetDiagnosticRun(), 'gpt-5.6-sol', '2026-11-12.1');
    $service->markSubmitted($attempt);
    $service->settle($attempt, [
        'input_tokens' => 1_000,
        'cached_input_tokens' => 0,
        'output_tokens' => 500,
        'total_tokens' => 1_500,
    ], 'resp_platform_limit_change');

    $committed = 20_000;
    $loweredLimit = 10_000;
    $configKey = $periodType === 'daily'
        ? 'ai_budget.daily_limit_micro_usd'
        : 'ai_budget.monthly_limit_micro_usd';
    config()->set($configKey, $loweredLimit);

    expect(fn () => $service->reserve(makeBudgetDiagnosticRun(), 'gpt-5.6-sol', '2026-11-12.1'))
        ->toThrow(RuntimeException::class, 'budget_exhausted');

    $period = AiBudgetPeriod::query()->where('period_type', $periodType)->sole();

    expect($period->limit_micro_usd)->toBe($loweredLimit)
        ->and($period->committed_micro_usd)->toBe($committed)
        ->and($period->reserved_micro_usd)->toBe(0);
})->with([
    'daily' => ['daily'],
    'monthly' => ['monthly'],
]);

it('updates tenant daily and monthly limits mid-period while preserving spend and blocking when already over a lowered cap', function (string $periodType) {
    config()->set('ai_budget.tenant_daily_limit_micro_usd', 5_000_000);
    config()->set('ai_budget.tenant_monthly_limit_micro_usd', 50_000_000);

    $tenant = Tenant::create([
        'name' => "Tenant Limit Change {$periodType}",
        'slug' => "tenant-limit-change-{$periodType}",
        'status' => Tenant::STATUS_ACTIVE,
    ]);
    $service = app(AiBudgetService::class);
    $attempt = $service->reserve(makeBudgetDiagnosticRun(1, $tenant), 'gpt-5.6-sol', '2026-11-12.1');
    $service->markSubmitted($attempt);
    $service->settle($attempt, [
        'input_tokens' => 1_000,
        'cached_input_tokens' => 0,
        'output_tokens' => 500,
        'total_tokens' => 1_500,
    ], 'resp_tenant_limit_change');

    $committed = 20_000;
    $loweredLimit = 10_000;
    $configKey = $periodType === 'daily'
        ? 'ai_budget.tenant_daily_limit_micro_usd'
        : 'ai_budget.tenant_monthly_limit_micro_usd';
    config()->set($configKey, $loweredLimit);

    expect(fn () => $service->reserve(makeBudgetDiagnosticRun(1, $tenant), 'gpt-5.6-sol', '2026-11-12.1'))
        ->toThrow(RuntimeException::class, 'budget_tenant_exhausted');

    $period = AiTenantBudgetPeriod::query()
        ->where('tenant_id', $tenant->id)
        ->where('period_type', $periodType)
        ->sole();

    expect($period->limit_micro_usd)->toBe($loweredLimit)
        ->and($period->committed_micro_usd)->toBe($committed)
        ->and($period->reserved_micro_usd)->toBe(0);
})->with([
    'daily' => ['daily'],
    'monthly' => ['monthly'],
]);

it('reserves against the actual request byte size instead of the hard max input bound', function () {
    $service = app(AiBudgetService::class);
    $analyzer = app(WhmcsDiagnosticAnalyzer::class);

    $smallRun = makeBudgetDiagnosticRun();
    $smallBytes = $analyzer->estimateRequestBytes($smallRun);
    $smallAttempt = $service->reserve($smallRun, 'gpt-5.6-sol', '2026-11-12.1');

    expect($smallBytes)->toBeLessThan(65_536)
        ->and($smallAttempt->reserved_micro_usd)->toBe(104_495)
        ->and($smallAttempt->reserved_micro_usd)->toBeLessThan(417_680);

    $service->releaseBeforeSubmit($smallAttempt, 'actual_size_small_release');

    $boundRun = makeBudgetDiagnosticRun();
    $payload = $boundRun->payload;
    $payload['system']['pad'] = '';
    $boundRun->forceFill(['payload' => $payload])->save();
    $withEmptyPad = $analyzer->estimateRequestBytes($boundRun->fresh());
    $payload['system']['pad'] = str_repeat('x', 65_536 - $withEmptyPad);
    $boundRun->forceFill(['payload' => $payload])->save();

    expect($analyzer->estimateRequestBytes($boundRun->fresh()))->toBe(65_536);

    $boundAttempt = $service->reserve($boundRun->fresh(), 'gpt-5.6-sol', '2026-11-12.1');

    expect($boundAttempt->reserved_micro_usd)->toBe(417_680);

    $service->markSubmitted($boundAttempt);
    $service->settle($boundAttempt, [
        'input_tokens' => 65_536,
        'cached_input_tokens' => 0,
        'output_tokens' => 3_000,
        'total_tokens' => 68_536,
    ], 'resp_actual_size_bound');

    expect($boundAttempt->fresh()->settled_micro_usd)->toBe(417_680)
        ->and($boundAttempt->fresh()->failure_code)->toBeNull()
        ->and($boundAttempt->fresh()->settled_micro_usd)->toBeLessThanOrEqual($boundAttempt->reserved_micro_usd);

    $oversizeRun = makeBudgetDiagnosticRun();
    $oversizePayload = $oversizeRun->payload;
    $oversizePayload['system']['pad'] = '';
    $oversizeRun->forceFill(['payload' => $oversizePayload])->save();
    $oversizeBase = $analyzer->estimateRequestBytes($oversizeRun->fresh());
    $oversizePayload['system']['pad'] = str_repeat('x', 65_536 - $oversizeBase + 1);
    $oversizeRun->forceFill(['payload' => $oversizePayload])->save();

    expect(fn () => $service->reserve($oversizeRun->fresh(), 'gpt-5.6-sol', '2026-11-12.1'))
        ->toThrow(RuntimeException::class, 'budget_input_limit_exceeded');
});
