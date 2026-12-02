<?php

use App\Http\Middleware\EnsureTwoFactorEnabled;
use App\Models\Plan;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'operations.owner_email' => 'owner@example.test',
        'billing.default_gateway' => 'kelviq',
        'billing.kelviq.mode' => 'sandbox',
        'billing.kelviq.api_key' => 'kq_'.Str::random(24),
        'billing.kelviq.webhook_secret' => 'kq_whsec_'.Str::random(24),
    ]);
    $this->withoutMiddleware(EnsureTwoFactorEnabled::class);
});

it('exposes a readiness checklist without secret values on the gateway page', function () {
    $this->seed(PlanSeeder::class);
    priceSeededCatalog();

    foreach (['starter', 'growth', 'business'] as $code) {
        Plan::query()->where('code', $code)->update([
            'kelviq_plan_identifier_monthly' => $code.'-m',
            'kelviq_plan_identifier_yearly' => $code.'-y',
        ]);
    }

    $owner = User::factory()->withTwoFactor()->create(['email' => 'owner@example.test']);

    $this->actingAs($owner)
        ->get(route('platform.billing.gateway'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('platform/billing/gateway')
            ->where('readiness.ready', true)
            ->where('readiness.api_key_configured', true)
            ->where('readiness.webhook_secret_configured', true)
            ->where('readiness.prices_confirmed', true)
            ->has('readiness.plans')
            ->missing('gateway.api_key')
            ->missing('gateway.webhook_secret')
            ->etc());
});
