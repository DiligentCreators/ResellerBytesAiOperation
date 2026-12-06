import { Form, Head, Link } from '@inertiajs/react';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/dates';

type GatewayStatus = {
    driver: string;
    kelviq_mode: string;
    api_key_configured: boolean;
    webhook_secret_configured: boolean;
    webhook_url: string;
    last_webhook_received_at: string | null;
    failed_webhook_count: number;
};

type ReadinessPlan = {
    code: string;
    name: string;
    monthly_active: boolean;
    yearly_active: boolean;
    kelviq_plan_identifier_monthly_set: boolean;
    kelviq_plan_identifier_yearly_set: boolean;
    prices_confirmed: boolean;
    identifiers_ready: boolean;
};

type Readiness = {
    ready: boolean;
    gateway_is_kelviq: boolean;
    environment_is_live: boolean;
    api_key_configured: boolean;
    webhook_secret_configured: boolean;
    prices_confirmed: boolean;
    send_trial_period: boolean;
    plans: ReadinessPlan[];
    missing: string[];
};

type WebhookRow = {
    id: number;
    event_type: string;
    status: string;
    received_at: string | null;
    tenant_id: string;
    attempts: number;
    last_error_code: string | null;
};

type Props = {
    gateway: GatewayStatus;
    readiness: Readiness;
    recentWebhooks: WebhookRow[];
    canManageSettings?: boolean;
};

function BoolPill({ value, label }: { value: boolean; label: string }) {
    return (
        <div className="rounded-lg border border-border bg-white p-4">
            <p className="text-xs font-semibold text-muted-foreground">
                {label}
            </p>
            <p
                className={`mt-2 text-sm font-semibold ${value ? 'text-[#059669]' : 'text-[#DC2626]'}`}
            >
                {value ? 'Configured' : 'Missing'}
            </p>
        </div>
    );
}

function CheckRow({ ok, label }: { ok: boolean; label: string }) {
    return (
        <li className="flex items-start gap-2 text-sm">
            <span
                className={`mt-0.5 font-semibold ${ok ? 'text-[#059669]' : 'text-[#DC2626]'}`}
                aria-hidden
            >
                {ok ? '✓' : '✗'}
            </span>
            <span className={ok ? 'text-foreground' : 'text-[#DC2626]'}>
                {label}
            </span>
        </li>
    );
}

export default function PlatformBillingGatewayPage({
    gateway,
    readiness,
    recentWebhooks,
    canManageSettings = false,
}: Props) {
    return (
        <>
            <Head title="Billing gateway" />
            <div className="mx-auto max-w-5xl space-y-8 p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <Link
                            href="/platform/billing"
                            className="text-sm font-semibold text-primary"
                        >
                            ← Platform billing
                        </Link>
                        <h1 className="mt-2 text-2xl font-bold tracking-tight">
                            Payment gateway
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Status only. Secret values are never shown.
                        </p>
                    </div>
                    {canManageSettings ? (
                        <Link
                            href="/platform/billing/settings"
                            className="text-sm font-semibold text-primary"
                        >
                            Billing settings →
                        </Link>
                    ) : null}
                </div>

                <section className="space-y-3 rounded-lg border border-border bg-white p-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="text-base font-semibold">
                            Go-live readiness
                        </h2>
                        <p
                            className={`text-sm font-semibold ${readiness.ready ? 'text-[#059669]' : 'text-[#DC2626]'}`}
                        >
                            {readiness.ready ? 'Ready' : 'Not ready'}
                        </p>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        Checklist uses set / not set only. Run{' '}
                        <code className="rounded bg-[#F7F9FB] px-1 py-0.5 font-mono text-xs">
                            php artisan billing:kelviq:check
                        </code>{' '}
                        for the same report plus a harmless API probe.
                    </p>
                    <ul className="space-y-2">
                        <CheckRow
                            ok={readiness.gateway_is_kelviq}
                            label={`Active gateway is kelviq (current: ${gateway.driver})`}
                        />
                        <CheckRow
                            ok={readiness.api_key_configured}
                            label={`API key for ${gateway.kelviq_mode} mode`}
                        />
                        <CheckRow
                            ok={readiness.webhook_secret_configured}
                            label={`Webhook secret for ${gateway.kelviq_mode} mode`}
                        />
                        <CheckRow
                            ok={readiness.prices_confirmed}
                            label="Catalog prices confirmed (no public placeholders)"
                        />
                        <CheckRow
                            ok={readiness.plans.every(
                                (plan) => plan.identifiers_ready,
                            )}
                            label="Kelviq plan identifiers set for every active interval"
                        />
                        <CheckRow
                            ok={true}
                            label={`Environment: ${gateway.kelviq_mode}${readiness.environment_is_live ? ' (live)' : ' (sandbox)'}`}
                        />
                    </ul>
                    <p className="text-sm text-muted-foreground">
                        TrialPeriod send flag:{' '}
                        <span className="font-semibold text-foreground">
                            {readiness.send_trial_period
                                ? 'ON'
                                : 'OFF (default)'}
                        </span>
                        . Card-required trials only include{' '}
                        <code className="rounded bg-[#F7F9FB] px-1 py-0.5 font-mono text-xs">
                            trialPeriod
                        </code>{' '}
                        when this is ON.
                    </p>

                    {readiness.plans.length > 0 ? (
                        <div className="overflow-x-auto rounded-lg border border-border">
                            <table className="min-w-full text-left text-sm">
                                <thead className="bg-[#F7F9FB] text-xs font-semibold text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2">Plan</th>
                                        <th className="px-3 py-2">
                                            Monthly id
                                        </th>
                                        <th className="px-3 py-2">Yearly id</th>
                                        <th className="px-3 py-2">Prices</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {readiness.plans.map((plan) => (
                                        <tr
                                            key={plan.code}
                                            className="border-t border-border"
                                        >
                                            <td className="px-3 py-2">
                                                {plan.name}{' '}
                                                <span className="text-muted-foreground">
                                                    ({plan.code})
                                                </span>
                                            </td>
                                            <td className="px-3 py-2">
                                                {!plan.monthly_active
                                                    ? 'n/a'
                                                    : plan.kelviq_plan_identifier_monthly_set
                                                      ? 'Set'
                                                      : 'Missing'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {!plan.yearly_active
                                                    ? 'n/a'
                                                    : plan.kelviq_plan_identifier_yearly_set
                                                      ? 'Set'
                                                      : 'Missing'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {plan.prices_confirmed
                                                    ? 'Confirmed'
                                                    : 'Unconfirmed'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ) : null}

                    {readiness.missing.length > 0 ? (
                        <div>
                            <p className="text-xs font-semibold text-muted-foreground">
                                Missing codes
                            </p>
                            <ul className="mt-1 list-inside list-disc font-mono text-xs text-[#DC2626]">
                                {readiness.missing.map((code) => (
                                    <li key={code}>{code}</li>
                                ))}
                            </ul>
                        </div>
                    ) : null}
                </section>

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div className="rounded-lg border border-border bg-white p-4">
                        <p className="text-xs font-semibold text-muted-foreground">
                            Active driver
                        </p>
                        <p className="mt-2 text-sm font-semibold tabular-nums">
                            {gateway.driver}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-white p-4">
                        <p className="text-xs font-semibold text-muted-foreground">
                            Kelviq mode
                        </p>
                        <p className="mt-2 text-sm font-semibold tabular-nums">
                            {gateway.kelviq_mode}
                        </p>
                    </div>
                    <BoolPill
                        value={gateway.api_key_configured}
                        label="API key"
                    />
                    <BoolPill
                        value={gateway.webhook_secret_configured}
                        label="Webhook secret"
                    />
                    <div className="rounded-lg border border-border bg-white p-4 sm:col-span-2">
                        <p className="text-xs font-semibold text-muted-foreground">
                            Webhook URL (register in Kelviq)
                        </p>
                        <p className="mt-2 font-mono text-sm break-all">
                            {gateway.webhook_url}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-white p-4">
                        <p className="text-xs font-semibold text-muted-foreground">
                            Last webhook received
                        </p>
                        <p className="mt-2 text-sm tabular-nums">
                            {formatDateTime(gateway.last_webhook_received_at)}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-white p-4">
                        <p className="text-xs font-semibold text-muted-foreground">
                            Failed / dead-lettered
                        </p>
                        <p className="mt-2 text-sm font-semibold tabular-nums">
                            {gateway.failed_webhook_count}
                        </p>
                    </div>
                </div>

                <div className="space-y-3">
                    <h2 className="text-base font-semibold">
                        Recent Kelviq webhooks
                    </h2>
                    <div className="overflow-x-auto rounded-lg border border-border">
                        <table className="min-w-full text-left text-sm">
                            <thead className="bg-[#F7F9FB] text-xs font-semibold text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2">ID</th>
                                    <th className="px-3 py-2">Type</th>
                                    <th className="px-3 py-2">Status</th>
                                    <th className="px-3 py-2">Received</th>
                                    <th className="px-3 py-2">Attempts</th>
                                    <th className="px-3 py-2">Replay</th>
                                </tr>
                            </thead>
                            <tbody>
                                {recentWebhooks.length === 0 && (
                                    <tr>
                                        <td
                                            colSpan={6}
                                            className="px-3 py-6 text-center text-muted-foreground"
                                        >
                                            No Kelviq webhooks stored yet.
                                        </td>
                                    </tr>
                                )}
                                {recentWebhooks.map((row) => (
                                    <tr
                                        key={row.id}
                                        className="border-t border-border"
                                    >
                                        <td className="px-3 py-2 tabular-nums">
                                            {row.id}
                                        </td>
                                        <td className="px-3 py-2">
                                            {row.event_type}
                                        </td>
                                        <td className="px-3 py-2">
                                            <StatusBadge status={row.status} />
                                        </td>
                                        <td className="px-3 py-2 tabular-nums">
                                            {formatDateTime(row.received_at)}
                                        </td>
                                        <td className="px-3 py-2 tabular-nums">
                                            {row.attempts}
                                        </td>
                                        <td className="px-3 py-2">
                                            <Form
                                                action={`/platform/billing/gateway/webhooks/${row.id}/replay`}
                                                method="post"
                                            >
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    variant="outline"
                                                    className="border-border text-primary"
                                                >
                                                    Replay
                                                </Button>
                                            </Form>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </>
    );
}
