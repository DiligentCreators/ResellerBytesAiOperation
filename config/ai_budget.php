<?php

$tenantMonthlyFallbackMicroUsd = 50_000_000;
$tenantMonthlyLimitMicroUsd = (int) env('AI_TENANT_MONTHLY_BUDGET_MICRO_USD', $tenantMonthlyFallbackMicroUsd);
$tenantDailyEnv = env('AI_TENANT_DAILY_BUDGET_MICRO_USD');

return [
    'daily_limit_micro_usd' => (int) env('AI_DAILY_BUDGET_MICRO_USD', 100_000_000),
    'monthly_limit_micro_usd' => (int) env('AI_MONTHLY_BUDGET_MICRO_USD', 1_000_000_000),
    // Always a concrete int: explicit env, otherwise tenant monthly / 10 (5_000_000 by default).
    // Applies to no-plan tenants only; plan tenants always use plan monthly / 10.
    'tenant_daily_limit_micro_usd' => $tenantDailyEnv !== null && $tenantDailyEnv !== ''
        ? (int) $tenantDailyEnv
        : intdiv($tenantMonthlyLimitMicroUsd, 10),
    // Literal default so tenant fallback does not inherit the platform monthly (1B).
    'tenant_monthly_limit_micro_usd' => $tenantMonthlyLimitMicroUsd,
    'plan_monthly_limit_micro_usd' => [
        'starter' => (int) env('AI_PLAN_STARTER_MONTHLY_BUDGET_MICRO_USD', 5_000_000),
        'growth' => (int) env('AI_PLAN_GROWTH_MONTHLY_BUDGET_MICRO_USD', 25_000_000),
        'business' => (int) env('AI_PLAN_BUSINESS_MONTHLY_BUDGET_MICRO_USD', 100_000_000),
        'enterprise' => (int) env('AI_PLAN_ENTERPRISE_MONTHLY_BUDGET_MICRO_USD', 500_000_000),
    ],
    'max_input_bytes' => (int) env('AI_MAX_INPUT_BYTES', 65_536),
    'max_output_tokens' => (int) env('AI_MAX_OUTPUT_TOKENS', 3_000),
    'price_cards' => [
        'gpt-5.6-sol' => [
            'version' => '2026-12-02.gpt-5.6-sol.short-context.v1',
            'input_tenths_micro_usd_per_token' => 50,
            'output_tenths_micro_usd_per_token' => 300,
            'cached_input_tenths_micro_usd_per_token' => 5,
            'valid_until' => '2027-03-02T23:59:59Z',
        ],
    ],
];
