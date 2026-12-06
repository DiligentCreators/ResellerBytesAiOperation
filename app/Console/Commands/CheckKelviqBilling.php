<?php

namespace App\Console\Commands;

use App\Billing\Kelviq\KelviqClient;
use App\Services\Billing\KelviqGoLiveReadiness;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('billing:kelviq:check')]
#[Description('Validate Kelviq billing go-live readiness (never prints secrets)')]
class CheckKelviqBilling extends Command
{
    public function handle(KelviqClient $client, KelviqGoLiveReadiness $readiness): int
    {
        $report = $readiness->report();

        $this->info('Kelviq billing go-live readiness');
        $this->line('gateway='.$report['gateway']);
        $this->line('gateway_is_kelviq='.($report['gateway_is_kelviq'] ? 'yes' : 'no'));
        $this->line('mode='.$report['mode']);
        $this->line('environment_is_live='.($report['environment_is_live'] ? 'yes' : 'no'));
        $this->line('api_key_configured='.($report['api_key_configured'] ? 'yes' : 'no'));
        $this->line('webhook_secret_configured='.($report['webhook_secret_configured'] ? 'yes' : 'no'));
        $this->line('prices_confirmed='.($report['prices_confirmed'] ? 'yes' : 'no'));
        $this->line('catalog_has_unconfirmed_prices='.($report['catalog_has_unconfirmed_prices'] ? 'yes' : 'no'));
        $this->line('send_trial_period='.($report['send_trial_period'] ? 'yes' : 'no'));
        $this->line('webhook_url='.url('/webhooks/kelviq'));

        $this->newLine();
        $this->line('Plan Kelviq identifiers (set/not set only):');
        if ($report['plans'] === []) {
            $this->line('  (no public active purchasable plans)');
        }

        foreach ($report['plans'] as $plan) {
            $monthly = $plan['monthly_active']
                ? ($plan['kelviq_plan_identifier_monthly_set'] ? 'set' : 'MISSING')
                : 'n/a';
            $yearly = $plan['yearly_active']
                ? ($plan['kelviq_plan_identifier_yearly_set'] ? 'set' : 'MISSING')
                : 'n/a';
            $prices = $plan['prices_confirmed'] ? 'confirmed' : 'UNCONFIRMED';
            $this->line(sprintf(
                '  %s monthly=%s yearly=%s prices=%s',
                $plan['code'],
                $monthly,
                $yearly,
                $prices,
            ));
        }

        $remoteOk = null;
        if ($report['api_key_configured']) {
            try {
                $client->listWebhookLogs(pageSize: 1);
                $this->info('Remote read OK: GET /webhook/logs/');
                $remoteOk = true;
            } catch (Throwable $exception) {
                $this->error('Remote read failed: '.$exception->getMessage());
                $remoteOk = false;
            }
        } else {
            $this->warn('No API key configured; skipping remote read.');
        }

        if ($report['missing'] !== []) {
            $this->newLine();
            $this->error('Not ready. Missing:');
            foreach ($report['missing'] as $code) {
                $this->line('  - '.$code);
            }
        }

        if ($report['ready'] && $remoteOk !== false) {
            $this->info('Ready for Kelviq go-live (credentials present, prices confirmed, plan ids set).');

            return self::SUCCESS;
        }

        return self::FAILURE;
    }
}
