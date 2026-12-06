<?php

namespace App\Services\Billing;

use App\Models\Plan;

/**
 * Fail-closed Kelviq go-live readiness snapshot for Artisan and the platform UI.
 * Never includes secret values — only present/absent and plan identifier presence.
 */
class KelviqGoLiveReadiness
{
    public function __construct(private readonly BillingSettings $settings) {}

    /**
     * @return array{
     *     ready: bool,
     *     gateway: string,
     *     gateway_is_kelviq: bool,
     *     mode: string,
     *     environment_is_live: bool,
     *     api_key_configured: bool,
     *     webhook_secret_configured: bool,
     *     prices_confirmed: bool,
     *     catalog_has_unconfirmed_prices: bool,
     *     send_trial_period: bool,
     *     plans: list<array{
     *         code: string,
     *         name: string,
     *         monthly_active: bool,
     *         yearly_active: bool,
     *         kelviq_plan_identifier_monthly_set: bool,
     *         kelviq_plan_identifier_yearly_set: bool,
     *         prices_confirmed: bool,
     *         identifiers_ready: bool
     *     }>,
     *     missing: list<string>
     * }
     */
    public function report(): array
    {
        $gateway = $this->settings->gateway();
        $mode = $this->settings->kelviqMode();
        $apiKeyConfigured = $this->settings->kelviqApiKey() !== '';
        $webhookSecretConfigured = $this->settings->kelviqWebhookSecret() !== '';
        $catalogHasUnconfirmed = Plan::catalogHasUnconfirmedPrices();
        $sendTrialPeriod = (bool) config('billing.kelviq.send_trial_period', false);

        $plans = Plan::query()
            ->where('is_active', true)
            ->where('is_public', true)
            ->where('is_contact_sales', false)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get([
                'code',
                'name',
                'monthly_active',
                'yearly_active',
                'kelviq_plan_identifier_monthly',
                'kelviq_plan_identifier_yearly',
                'prices_confirmed_at',
            ]);

        $planRows = [];
        $missing = [];

        if ($gateway !== 'kelviq') {
            $missing[] = 'gateway_not_kelviq';
        }

        if (! $apiKeyConfigured) {
            $missing[] = 'api_key_missing';
        }

        if (! $webhookSecretConfigured) {
            $missing[] = 'webhook_secret_missing';
        }

        if ($catalogHasUnconfirmed) {
            $missing[] = 'catalog_prices_unconfirmed';
        }

        foreach ($plans as $plan) {
            $monthlySet = is_string($plan->kelviq_plan_identifier_monthly)
                && $plan->kelviq_plan_identifier_monthly !== '';
            $yearlySet = is_string($plan->kelviq_plan_identifier_yearly)
                && $plan->kelviq_plan_identifier_yearly !== '';
            $planPricesConfirmed = $plan->prices_confirmed_at !== null;

            $identifiersReady = true;
            if ($plan->monthly_active && ! $monthlySet) {
                $identifiersReady = false;
                $missing[] = 'plan_'.$plan->code.'_kelviq_identifier_monthly_missing';
            }
            if ($plan->yearly_active && ! $yearlySet) {
                $identifiersReady = false;
                $missing[] = 'plan_'.$plan->code.'_kelviq_identifier_yearly_missing';
            }
            if (! $planPricesConfirmed) {
                $missing[] = 'plan_'.$plan->code.'_prices_unconfirmed';
            }

            $planRows[] = [
                'code' => (string) $plan->code,
                'name' => (string) $plan->name,
                'monthly_active' => (bool) $plan->monthly_active,
                'yearly_active' => (bool) $plan->yearly_active,
                'kelviq_plan_identifier_monthly_set' => $monthlySet,
                'kelviq_plan_identifier_yearly_set' => $yearlySet,
                'prices_confirmed' => $planPricesConfirmed,
                'identifiers_ready' => $identifiersReady,
            ];
        }

        $missing = array_values(array_unique($missing));

        return [
            'ready' => $missing === [],
            'gateway' => $gateway,
            'gateway_is_kelviq' => $gateway === 'kelviq',
            'mode' => $mode,
            'environment_is_live' => $mode === 'live',
            'api_key_configured' => $apiKeyConfigured,
            'webhook_secret_configured' => $webhookSecretConfigured,
            'prices_confirmed' => ! $catalogHasUnconfirmed,
            'catalog_has_unconfirmed_prices' => $catalogHasUnconfirmed,
            'send_trial_period' => $sendTrialPeriod,
            'plans' => $planRows,
            'missing' => $missing,
        ];
    }
}
