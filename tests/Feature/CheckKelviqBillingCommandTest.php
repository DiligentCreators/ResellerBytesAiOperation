<?php

use App\Models\Plan;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'billing.default_gateway' => 'kelviq',
        'billing.kelviq.mode' => 'sandbox',
        'billing.kelviq.api_key' => '',
        'billing.kelviq.webhook_secret' => '',
        'billing.kelviq.sandbox_base_url' => 'https://sandboxapi.kelviq.com/api/v1',
        'billing.kelviq.send_trial_period' => false,
    ]);
});

it('fails closed when kelviq credentials and plan identifiers are missing', function () {
    $this->seed(PlanSeeder::class);
    priceSeededCatalog();

    $this->artisan('billing:kelviq:check')
        ->assertFailed()
        ->expectsOutputToContain('api_key_configured=no')
        ->expectsOutputToContain('webhook_secret_configured=no')
        ->expectsOutputToContain('Not ready');
});

it('succeeds when credentials, confirmed prices, and plan ids are present', function () {
    $this->seed(PlanSeeder::class);
    priceSeededCatalog();

    $apiKey = 'kq_'.Str::random(24);
    $webhookSecret = 'kq_whsec_'.Str::random(24);
    config([
        'billing.kelviq.api_key' => $apiKey,
        'billing.kelviq.webhook_secret' => $webhookSecret,
    ]);

    Plan::query()->whereIn('code', ['starter', 'growth', 'business'])->update([
        'kelviq_plan_identifier_monthly' => 'plan-m',
        'kelviq_plan_identifier_yearly' => 'plan-y',
    ]);

    // Unique per-plan ids after the bulk update above.
    foreach (['starter', 'growth', 'business'] as $code) {
        Plan::query()->where('code', $code)->update([
            'kelviq_plan_identifier_monthly' => $code.'-monthly',
            'kelviq_plan_identifier_yearly' => $code.'-yearly',
        ]);
    }

    Http::fake([
        'https://sandboxapi.kelviq.com/api/v1/webhook/logs*' => Http::response(['results' => []], 200),
    ]);

    $this->artisan('billing:kelviq:check')
        ->assertSuccessful()
        ->expectsOutputToContain('api_key_configured=yes')
        ->expectsOutputToContain('webhook_secret_configured=yes')
        ->expectsOutputToContain('prices_confirmed=yes')
        ->expectsOutputToContain('Ready for Kelviq go-live');
});

it('fails when catalog prices are unconfirmed even with credentials', function () {
    $this->seed(PlanSeeder::class);

    // Activate a public plan with amounts but leave prices_confirmed_at null.
    Plan::query()->where('code', 'starter')->update([
        'is_active' => true,
        'is_public' => true,
        'price_monthly_minor' => 1000,
        'price_yearly_minor' => 10000,
        'prices_confirmed_at' => null,
        'kelviq_plan_identifier_monthly' => 'starter-monthly',
        'kelviq_plan_identifier_yearly' => 'starter-yearly',
    ]);

    config([
        'billing.kelviq.api_key' => 'kq_'.Str::random(24),
        'billing.kelviq.webhook_secret' => 'kq_whsec_'.Str::random(24),
    ]);

    Http::fake([
        'https://sandboxapi.kelviq.com/api/v1/webhook/logs*' => Http::response(['results' => []], 200),
    ]);

    $this->artisan('billing:kelviq:check')
        ->assertFailed()
        ->expectsOutputToContain('catalog_has_unconfirmed_prices=yes')
        ->expectsOutputToContain('catalog_prices_unconfirmed');
});
