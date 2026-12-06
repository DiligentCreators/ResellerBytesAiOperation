<?php

use App\Models\Plan;
use App\Services\Billing\KelviqGoLiveReadiness;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('reports missing gateway credentials and plan identifiers without secrets', function () {
    $this->seed(PlanSeeder::class);
    priceSeededCatalog();

    config([
        'billing.default_gateway' => 'sandbox',
        'billing.kelviq.mode' => 'live',
        'billing.kelviq.api_key' => '',
        'billing.kelviq.webhook_secret' => '',
    ]);

    $report = app(KelviqGoLiveReadiness::class)->report();
    $encoded = json_encode($report);

    expect($report['ready'])->toBeFalse()
        ->and($report['gateway_is_kelviq'])->toBeFalse()
        ->and($report['environment_is_live'])->toBeTrue()
        ->and($report['api_key_configured'])->toBeFalse()
        ->and($report['missing'])->toContain('gateway_not_kelviq')
        ->and($report['missing'])->toContain('api_key_missing')
        ->and($report['missing'])->toContain('webhook_secret_missing')
        ->and($encoded)->not->toContain('kq_')
        ->and($encoded)->not->toContain('whsec');
});

it('is ready when kelviq credentials and identifiers are configured', function () {
    $this->seed(PlanSeeder::class);
    priceSeededCatalog();

    config([
        'billing.default_gateway' => 'kelviq',
        'billing.kelviq.mode' => 'sandbox',
        'billing.kelviq.api_key' => 'kq_'.Str::random(24),
        'billing.kelviq.webhook_secret' => 'kq_whsec_'.Str::random(24),
    ]);

    foreach (['starter', 'growth', 'business'] as $code) {
        Plan::query()->where('code', $code)->update([
            'kelviq_plan_identifier_monthly' => $code.'-m',
            'kelviq_plan_identifier_yearly' => $code.'-y',
        ]);
    }

    $report = app(KelviqGoLiveReadiness::class)->report();

    expect($report['ready'])->toBeTrue()
        ->and($report['missing'])->toBe([])
        ->and($report['prices_confirmed'])->toBeTrue()
        ->and($report['plans'])->not->toBeEmpty();
});
