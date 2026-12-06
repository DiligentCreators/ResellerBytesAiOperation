<?php

use App\Billing\Kelviq\KelviqPaymentGateway;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentGatewayManager;
use Database\Seeders\PlanSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;

function kelviqGatewayFixture(): array
{
    test()->seed(PlanSeeder::class);
    priceSeededCatalog();
    config()->set('billing.default_gateway', 'kelviq');
    config()->set('billing.kelviq.mode', 'sandbox');
    config()->set('billing.kelviq.api_key', 'kq_'.Str::random(24));
    config()->set('billing.kelviq.webhook_secret', 'kq_whsec_'.Str::random(32));

    $tenant = Tenant::create([
        'name' => 'Kelviq Gateway Tenant',
        'slug' => 'kelviq-gw-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
        'country_code' => 'US',
    ]);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $tenant->memberships()->create([
        'user_id' => $user->id,
        'role' => TenantMembership::ROLE_OWNER,
        'status' => TenantMembership::STATUS_ACTIVE,
        'accepted_at' => now(),
    ]);
    $plan = Plan::query()->where('code', 'starter')->firstOrFail();
    $plan->forceFill([
        'kelviq_plan_identifier_monthly' => 'starter-monthly',
        'kelviq_plan_identifier_yearly' => 'starter-yearly',
    ])->save();

    return [$tenant, $user, $plan];
}

function kelviqBillingDetails(): array
{
    return [
        'company_name' => 'Kelviq Co',
        'billing_email' => 'billing@kelviq-test.test',
        'country' => 'US',
        'address_line1' => '1 Main St',
        'city' => 'Austin',
        'state' => 'TX',
        'postal_code' => '78701',
        'tax_id' => null,
    ];
}

it('builds the documented Kelviq checkout session request shape', function () {
    [$tenant, $user, $plan] = kelviqGatewayFixture();
    Http::preventStrayRequests();
    Http::fake([
        'https://sandboxapi.kelviq.com/api/v1/customers/*' => Http::response(['customerId' => 'acct_kelviq_x'], 201),
        'https://sandboxapi.kelviq.com/api/v1/checkout/*' => Http::response([
            'checkoutUrl' => 'https://www.kelviq.com/checkout/cs_test/',
            'checkoutSessionId' => 'cs_test_abc',
        ], 200),
    ]);

    $result = app(CheckoutService::class)->begin(
        $tenant->id,
        $user,
        $plan,
        'monthly',
        kelviqBillingDetails(),
    );

    expect($result['checkout_url'])->toBe('https://www.kelviq.com/checkout/cs_test/')
        ->and($result['subscription']->billing_provider)->toBe('kelviq')
        ->and($result['subscription']->provider_subscription_id)->toBeNull()
        ->and($result['subscription']->status)->toBe('incomplete');

    Http::assertSent(function ($request) use ($tenant, $plan) {
        if (! str_ends_with($request->url(), '/checkout/')) {
            return false;
        }

        $body = $request->data();

        return ($body['planIdentifier'] ?? null) === 'starter-monthly'
            && ($body['chargePeriod'] ?? null) === 'MONTHLY'
            && ($body['customerId'] ?? null) === 'acct_kelviq_'.str_replace('-', '', $tenant->id)
            && ($body['metadata']['tenant_id'] ?? null) === $tenant->id
            && ($body['metadata']['plan'] ?? null) === $plan->code
            && is_string($body['successUrl'] ?? null)
            && is_string($body['cancelUrl'] ?? null);
    });
});

it('refuses live mode checkout without key and webhook secret', function () {
    config()->set('billing.default_gateway', 'kelviq');
    config()->set('billing.kelviq.mode', 'live');
    config()->set('billing.kelviq.api_key', '');
    config()->set('billing.kelviq.webhook_secret', '');

    expect(fn () => app(PaymentGatewayManager::class)->driver('kelviq'))
        ->toThrow(RuntimeException::class, 'billing_kelviq_live_credentials_required');
});

it('treats duplicate Kelviq customer create as success and continues checkout', function () {
    [$tenant, $user, $plan] = kelviqGatewayFixture();
    $customerId = 'acct_kelviq_'.str_replace('-', '', $tenant->id);

    Http::preventStrayRequests();
    Http::fake(function ($request) use ($customerId) {
        $url = $request->url();
        if ($request->method() === 'POST' && str_contains($url, '/customers')) {
            return Http::response(['message' => 'already exists'], 409);
        }
        if ($request->method() === 'GET' && str_contains($url, '/customers/')) {
            return Http::response(['customerId' => $customerId], 200);
        }
        if (str_contains($url, '/checkout/')) {
            return Http::response([
                'checkoutUrl' => 'https://www.kelviq.com/checkout/cs_dup/',
                'checkoutSessionId' => 'cs_dup',
            ], 200);
        }

        return Http::response(['unexpected' => true], 500);
    });

    $result = app(CheckoutService::class)->begin(
        $tenant->id,
        $user,
        $plan,
        'monthly',
        kelviqBillingDetails(),
    );

    expect($result['checkout_url'])->toBe('https://www.kelviq.com/checkout/cs_dup/');
});

it('does not leak kelviq secrets into HTTP fakes or exceptions during checkout', function () {
    [$tenant, $user, $plan] = kelviqGatewayFixture();
    $apiKey = 'kq_secret_should_not_log_'.uniqid();
    $webhookSecret = 'kq_whsec_should_not_log_'.uniqid();
    config()->set('billing.kelviq.api_key', $apiKey);
    config()->set('billing.kelviq.webhook_secret', $webhookSecret);

    Http::preventStrayRequests();
    Http::fake([
        'https://sandboxapi.kelviq.com/api/v1/customers/*' => Http::response(['customerId' => 'acct'], 201),
        'https://sandboxapi.kelviq.com/api/v1/checkout/*' => Http::response([
            'checkoutUrl' => 'https://www.kelviq.com/checkout/cs_test/',
            'checkoutSessionId' => 'cs_test_abc',
        ], 200),
    ]);

    app(CheckoutService::class)->begin($tenant->id, $user, $plan, 'monthly', kelviqBillingDetails());

    $recorded = Http::recorded();
    foreach ($recorded as [$request]) {
        $encoded = json_encode($request->data());
        expect($encoded)->not->toContain($apiKey)
            ->and($encoded)->not->toContain($webhookSecret);
    }
});

it('refuses checkout when kelviq plan identifier is missing', function () {
    [$tenant, $user, $plan] = kelviqGatewayFixture();
    $plan->forceFill([
        'kelviq_plan_identifier_monthly' => null,
        'kelviq_plan_identifier_yearly' => null,
    ])->save();

    expect(fn () => app(CheckoutService::class)->begin(
        $tenant->id,
        $user,
        $plan,
        'monthly',
        kelviqBillingDetails(),
    ))->toThrow(InvalidArgumentException::class, 'billing_kelviq_plan_identifier_missing');
});

it('refuses checkout when catalog prices are unconfirmed', function () {
    [$tenant, $user, $plan] = kelviqGatewayFixture();
    Plan::query()->update(['prices_confirmed_at' => null]);

    expect(fn () => app(CheckoutService::class)->begin(
        $tenant->id,
        $user,
        $plan->fresh(),
        'monthly',
        kelviqBillingDetails(),
    ))->toThrow(InvalidArgumentException::class, 'billing_plan_prices_unconfirmed');
});

it('exposes kelviq as a payment gateway driver', function () {
    config()->set('billing.kelviq.mode', 'sandbox');
    config()->set('billing.kelviq.api_key', 'kq_'.Str::random(24));
    config()->set('billing.kelviq.webhook_secret', 'kq_whsec_'.Str::random(32));

    $gateway = app(PaymentGatewayManager::class)->driver('kelviq');

    expect($gateway)->toBeInstanceOf(KelviqPaymentGateway::class)
        ->and($gateway->driver())->toBe('kelviq');
});
