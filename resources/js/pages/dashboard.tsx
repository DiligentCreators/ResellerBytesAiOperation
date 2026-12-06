import { Deferred, Head, Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    AlertTriangle,
    ArrowDownRight,
    ArrowUpRight,
    CheckCircle2,
    Circle,
    Clock3,
    Download,
    HeartPulse,
    LayoutGrid,
    Server,
    ShieldAlert,
    Wrench,
} from 'lucide-react';
import { EmptyState } from '@/components/empty-state';
import { HealthSparkline } from '@/components/health-sparkline';
import { InfoTip } from '@/components/info-tip';
import { PageHeader } from '@/components/page-header';
import { requestProductTour } from '@/components/product-tour-host';
import { SeverityBadge } from '@/components/severity-badge';
import { StatCard } from '@/components/stat-card';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useWorkspaceTimezone } from '@/hooks/use-workspace-timezone';
import { formatDateTime } from '@/lib/dates';
import { helpText } from '@/lib/help-text';
import {
    dismissGettingStarted,
    show as onboarding,
} from '@/actions/App/Http/Controllers/OnboardingController';
import { edit as editSecurity } from '@/routes/security';

type DashboardStats = {
    active_integrations: number;
    total_runs: number;
    open_findings: number;
    critical_findings: number;
    awaiting_safe_actions?: number;
    needs_recheck?: number;
};

type DiagnosticRun = {
    id: string;
    snapshot_uuid: string;
    status: string;
    collected_at: string | null;
    received_at: string | null;
    whmcs_version: string;
    findings_count: number;
    integration_name: string;
};

type OnboardingChecklist = {
    needed: boolean;
    tenant_id: string | null;
    steps: {
        workspace: boolean;
        plan: boolean;
        whmcs: boolean;
        first_scan: boolean;
    };
};

type GettingStartedChecklist = {
    visible: boolean;
    dismissed: boolean;
    completed: boolean;
    tenant_id: string;
    items: {
        alert_channel: boolean;
        first_fix: boolean;
        invite_teammate: boolean;
    };
};

type HeartbeatState = 'unknown' | 'ok' | 'stale' | 'down';

type Installation = {
    id: string;
    name: string;
    status: string;
    addon_version: string | null;
    last_seen_at: string | null;
    last_heartbeat_at?: string | null;
    heartbeat_state?: HeartbeatState;
    runs_count: number;
    open_findings: number;
};

type NeedsYouNowItem = {
    id: string;
    title: string;
    severity: string;
    issue_key: string | null;
    fix_mode: string | null;
    priority: number;
    installation: string | null;
    primary_action: 'fix_now' | 'start_guide' | 'review';
};

type Props = {
    stats: DashboardStats;
    latestRuns: DiagnosticRun[];
    installations?: Installation[];
    health?: {
        score?: number | null;
        change_vs_last_week?: number | null;
        sparkline?: Array<{ date: string; score: number }>;
        last_scan_clean: boolean;
        open_critical_count?: number;
        open_warning_count?: number;
        open_info_count?: number;
        open_total_count?: number;
        top_open_finding?: { id: string; title: string } | null;
        low_score_message?: string | null;
        low_score_next_step?: string | null;
    };
    needsYouNow?: NeedsYouNowItem[] | undefined;
    timeSaved?:
        | {
              hours: number;
              hours_display: string;
              value_usd: number;
              value_display: string;
              hourly_rate_usd: number;
          }
        | null
        | undefined;
    recovered?:
        | {
              amount: number;
              display: string;
          }
        | null
        | undefined;
    addon: {
        version: string;
        download_available: boolean;
        ai_configured: boolean;
    };
    onboarding?: OnboardingChecklist | null;
    gettingStarted?: GettingStartedChecklist | null;
    nextStep?: {
        key: string;
        title: string;
        description: string;
        cta_label: string;
        cta_href: string;
    } | null;
};

function heartbeatBadge(state: HeartbeatState): {
    label: string;
    tone: 'success' | 'warning' | 'danger' | 'neutral';
} {
    switch (state) {
        case 'ok':
            return { label: 'Online', tone: 'success' };
        case 'stale':
            return { label: 'Quiet for 30 min', tone: 'warning' };
        case 'down':
            return { label: 'Offline', tone: 'danger' };
        default:
            return { label: 'Waiting for first contact', tone: 'neutral' };
    }
}

export default function Dashboard({
    stats,
    latestRuns,
    installations = [],
    health,
    needsYouNow = [],
    timeSaved = null,
    recovered = null,
    addon,
    onboarding: onboardingState,
    gettingStarted = null,
    nextStep = null,
}: Props) {
    const { auth } = usePage().props;
    const timezone = useWorkspaceTimezone();
    const firstName = auth.user?.name?.split(' ')[0] ?? 'there';
    const tenantId =
        gettingStarted?.tenant_id ??
        onboardingState?.tenant_id ??
        auth.tenants?.[0]?.id;
    const isPlatformOperator =
        auth.is_platform_admin || auth.is_platform_operator;
    const isEmptyWorkspace =
        stats.active_integrations === 0 &&
        stats.total_runs === 0 &&
        stats.open_findings === 0;

    const score = health?.score ?? null;
    const scoreChange = health?.change_vs_last_week ?? null;
    const sparkline = health?.sparkline ?? [];

    return (
        <>
            <Head title="Home" />
            <div className="flex flex-col gap-6">
                <PageHeader
                    title="Home"
                    description={`Good to see you, ${firstName}. Read-only health visibility for your WHMCS.`}
                    actions={
                        <div className="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={requestProductTour}
                                data-testid="dashboard-take-the-tour"
                            >
                                Take the tour
                            </Button>
                            <Button variant="outline" asChild>
                                <Link href="/reports/trends">
                                    Progress over time
                                </Link>
                            </Button>
                            <Button asChild>
                                <Link href="/whmcs-addon/setup">
                                    <Download className="size-4" aria-hidden />
                                    Connect WHMCS
                                </Link>
                            </Button>
                        </div>
                    }
                />

                {nextStep ? (
                    <section
                        className="rounded-lg border border-brand/30 bg-brand-50/70 p-5 shadow-xs dark:bg-brand/10"
                        data-testid="next-step-card"
                        data-tour="next-step"
                        data-next-step={nextStep.key}
                        aria-labelledby="next-step-title"
                    >
                        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                            <div className="min-w-0">
                                <p className="text-xs font-semibold tracking-wide text-brand uppercase">
                                    Next step
                                </p>
                                <h2
                                    id="next-step-title"
                                    className="mt-1 text-lg font-semibold tracking-tight"
                                >
                                    {nextStep.title}
                                </h2>
                                <p className="mt-1 text-sm text-muted-foreground">
                                    {nextStep.description}
                                </p>
                            </div>
                            <Button asChild className="shrink-0">
                                <Link
                                    href={nextStep.cta_href}
                                    data-testid="next-step-cta"
                                >
                                    {nextStep.cta_label}
                                </Link>
                            </Button>
                        </div>
                    </section>
                ) : null}

                {onboardingState?.needed && (
                    <section className="rounded-lg border border-dashed border-input bg-brand-50/60 p-5">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                            <div>
                                <h2 className="text-sm font-semibold">
                                    Finish setup (
                                    {
                                        (
                                            [
                                                'workspace',
                                                'plan',
                                                'whmcs',
                                                'first_scan',
                                            ] as const
                                        ).filter(
                                            (key) =>
                                                !onboardingState.steps[key],
                                        ).length
                                    }{' '}
                                    steps left)
                                </h2>
                                <p className="mt-1 text-sm text-muted-foreground">
                                    Complete setup to connect billing and WHMCS.
                                </p>
                                <ul className="mt-3 space-y-1.5 text-sm">
                                    {(
                                        [
                                            ['workspace', 'Workspace details'],
                                            ['plan', 'Choose a plan'],
                                            ['whmcs', 'Connect WHMCS'],
                                            ['first_scan', 'First check'],
                                        ] as const
                                    ).map(([key, label]) => {
                                        const done = onboardingState.steps[key];

                                        return (
                                            <li key={key}>
                                                {done ? (
                                                    <div className="flex items-center gap-2 text-muted-foreground">
                                                        <CheckCircle2
                                                            className="size-4 text-success-fg"
                                                            aria-hidden
                                                        />
                                                        <span className="line-through">
                                                            {label}
                                                        </span>
                                                    </div>
                                                ) : (
                                                    <Link
                                                        href={onboarding()}
                                                        className="flex items-center gap-2 font-medium text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-brand/40 focus-visible:outline-none"
                                                        data-onboarding-step={
                                                            key
                                                        }
                                                    >
                                                        <Circle
                                                            className="size-4 text-slate-brand"
                                                            aria-hidden
                                                        />
                                                        <span>{label}</span>
                                                    </Link>
                                                )}
                                            </li>
                                        );
                                    })}
                                </ul>
                            </div>
                            <Button asChild size="sm">
                                <Link href={onboarding()}>Continue setup</Link>
                            </Button>
                        </div>
                    </section>
                )}

                {gettingStarted?.visible ? (
                    <section
                        className="rounded-lg border border-border bg-card p-5 shadow-xs"
                        data-testid="getting-started"
                    >
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                            <div className="min-w-0 flex-1">
                                <h2 className="text-sm font-semibold">
                                    Your first steps
                                </h2>
                                <p className="mt-1 text-sm text-muted-foreground">
                                    Do these three and you are set.
                                </p>
                                <ul className="mt-3 space-y-2 text-sm">
                                    {(
                                        [
                                            [
                                                'alert_channel',
                                                'Get alerts by email or Slack',
                                                tenantId
                                                    ? `/tenants/${tenantId}/alerts`
                                                    : '/dashboard',
                                            ],
                                            [
                                                'first_fix',
                                                'Fix your first issue',
                                                '/fix-center',
                                            ],
                                            [
                                                'invite_teammate',
                                                'Invite a teammate',
                                                tenantId
                                                    ? `/tenants/${tenantId}/memberships`
                                                    : '/dashboard',
                                            ],
                                        ] as const
                                    ).map(([key, label, href]) => {
                                        const done = gettingStarted.items[key];

                                        return (
                                            <li key={key}>
                                                {done ? (
                                                    <div
                                                        className="flex items-center gap-2 rounded-md px-2 py-2 text-muted-foreground"
                                                        data-getting-started-row={
                                                            key
                                                        }
                                                        data-complete="true"
                                                    >
                                                        <CheckCircle2
                                                            className="size-4 text-success-fg"
                                                            aria-hidden
                                                        />
                                                        <span className="line-through">
                                                            {label}
                                                        </span>
                                                    </div>
                                                ) : (
                                                    <Link
                                                        href={href}
                                                        className="flex items-center gap-2 rounded-md px-2 py-2 font-medium text-foreground hover:bg-muted focus-visible:ring-2 focus-visible:ring-brand/40 focus-visible:outline-none"
                                                        data-getting-started-row={
                                                            key
                                                        }
                                                        data-complete="false"
                                                    >
                                                        <Circle
                                                            className="size-4 text-slate-brand"
                                                            aria-hidden
                                                        />
                                                        <span>{label}</span>
                                                    </Link>
                                                )}
                                            </li>
                                        );
                                    })}
                                </ul>
                            </div>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    router.post(dismissGettingStarted.url())
                                }
                            >
                                Dismiss
                            </Button>
                        </div>
                    </section>
                ) : null}

                {isEmptyWorkspace && !onboardingState?.needed ? (
                    <EmptyState
                        icon={LayoutGrid}
                        title="Welcome. Let us connect your WHMCS."
                        description="It takes about 10 minutes. We only read technical signals, never customer data."
                        action={
                            <div className="flex flex-col items-start gap-2">
                                <Button size="sm" asChild>
                                    <Link href="/integrations">
                                        Connect WHMCS
                                    </Link>
                                </Button>
                                {!auth.two_factor_enabled ? (
                                    <p className="text-xs text-muted-foreground">
                                        Tip: turn on{' '}
                                        <Link
                                            href={editSecurity()}
                                            className="underline underline-offset-2 hover:no-underline"
                                        >
                                            two-factor authentication
                                        </Link>{' '}
                                        in Settings for extra security.
                                    </p>
                                ) : null}
                            </div>
                        }
                    />
                ) : null}

                <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                    <Card data-tour="health-score">
                        <CardHeader className="pb-2">
                            <div className="flex items-start justify-between gap-2">
                                <div>
                                    <div className="flex items-center gap-1.5">
                                        <CardTitle className="text-sm font-medium text-muted-foreground">
                                            Health score
                                        </CardTitle>
                                        <InfoTip
                                            label="Health score"
                                            text={helpText.healthScore}
                                            data-testid="health-score-info"
                                        />
                                    </div>
                                    {score != null ? (
                                        <p className="mt-2 text-3xl font-semibold tracking-tight">
                                            {score}
                                        </p>
                                    ) : (
                                        <p className="mt-2 text-sm font-medium tracking-tight">
                                            Waiting for your first check
                                        </p>
                                    )}
                                    {score != null &&
                                    score < 20 &&
                                    health?.low_score_message ? (
                                        <p className="mt-2 text-xs leading-5 text-muted-foreground">
                                            {health.low_score_message}{' '}
                                            {health.top_open_finding ? (
                                                <>
                                                    Next step: fix{' '}
                                                    <Link
                                                        href={`/findings/${health.top_open_finding.id}`}
                                                        className="text-brand underline-offset-2 hover:underline"
                                                    >
                                                        '
                                                        {
                                                            health
                                                                .top_open_finding
                                                                .title
                                                        }
                                                        '
                                                    </Link>{' '}
                                                    in{' '}
                                                    <Link
                                                        href="/fix-center"
                                                        className="text-brand underline-offset-2 hover:underline"
                                                    >
                                                        Fix issues
                                                    </Link>
                                                    .
                                                </>
                                            ) : (
                                                <Link
                                                    href="/fix-center"
                                                    className="text-brand underline-offset-2 hover:underline"
                                                >
                                                    {health.low_score_next_step}
                                                </Link>
                                            )}
                                        </p>
                                    ) : null}
                                </div>
                                <HeartPulse
                                    className="size-4 text-slate-brand"
                                    aria-hidden
                                />
                            </div>
                        </CardHeader>
                        <CardContent className="space-y-3 pt-0">
                            <HealthSparkline
                                points={sparkline}
                                className="text-brand"
                            />
                            <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                {scoreChange != null ? (
                                    <span
                                        className={
                                            scoreChange >= 0
                                                ? 'inline-flex items-center gap-0.5 text-success-fg'
                                                : 'inline-flex items-center gap-0.5 text-danger-fg'
                                        }
                                    >
                                        {scoreChange >= 0 ? (
                                            <ArrowUpRight
                                                className="size-3.5"
                                                aria-hidden
                                            />
                                        ) : (
                                            <ArrowDownRight
                                                className="size-3.5"
                                                aria-hidden
                                            />
                                        )}
                                        {scoreChange >= 0 ? '+' : ''}
                                        {scoreChange} vs last week
                                    </span>
                                ) : (
                                    <span>No week-over-week change yet</span>
                                )}
                                <Link
                                    href="/reports/trends"
                                    className="text-brand underline-offset-2 hover:underline"
                                >
                                    View trends
                                </Link>
                            </div>
                        </CardContent>
                    </Card>

                    <Deferred
                        data="needsYouNow"
                        fallback={
                            <Card className="md:col-span-1 xl:col-span-1">
                                <CardHeader className="pb-2">
                                    <CardTitle className="text-sm font-medium text-muted-foreground">
                                        Needs your attention
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="pt-0">
                                    <div className="h-24 animate-pulse rounded-md bg-muted/60" />
                                </CardContent>
                            </Card>
                        }
                    >
                        <Card className="md:col-span-1 xl:col-span-1">
                            <CardHeader className="pb-2">
                                <div className="flex items-start justify-between gap-2">
                                    <div className="flex items-center gap-1.5">
                                        <CardTitle className="text-sm font-medium text-muted-foreground">
                                            Needs your attention
                                        </CardTitle>
                                        <InfoTip
                                            label="Needs your attention"
                                            text={helpText.needsYourAttention}
                                        />
                                    </div>
                                    <Wrench
                                        className="size-4 text-slate-brand"
                                        aria-hidden
                                    />
                                </div>
                            </CardHeader>
                            <CardContent className="pt-0">
                                {needsYouNow.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        All clear. We check again automatically.
                                    </p>
                                ) : (
                                    <ul className="space-y-3">
                                        {needsYouNow.map((item) => (
                                            <li
                                                key={item.id}
                                                className="rounded-md border border-border/70 px-3 py-2"
                                            >
                                                <p className="text-sm leading-snug font-medium">
                                                    {item.title}
                                                </p>
                                                <div className="mt-1 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                                    <span>
                                                        {item.installation ??
                                                            'Installation'}
                                                    </span>
                                                    <SeverityBadge
                                                        severity={item.severity}
                                                    />
                                                </div>
                                                <div className="mt-2">
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        asChild
                                                    >
                                                        <Link href="/fix-center">
                                                            {item.primary_action ===
                                                            'start_guide'
                                                                ? 'Show me how'
                                                                : item.primary_action ===
                                                                    'fix_now'
                                                                  ? 'Fix it for me'
                                                                  : 'Review'}
                                                        </Link>
                                                    </Button>
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </CardContent>
                        </Card>
                    </Deferred>

                    <Deferred
                        data={['timeSaved', 'recovered']}
                        fallback={
                            <Card>
                                <CardHeader className="pb-2">
                                    <CardTitle className="text-sm font-medium text-muted-foreground">
                                        Time you saved this month
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="pt-0">
                                    <div className="h-16 animate-pulse rounded-md bg-muted/60" />
                                </CardContent>
                            </Card>
                        }
                    >
                        <Card>
                            <CardHeader className="pb-2">
                                <div className="flex items-start justify-between gap-2">
                                    <div className="flex items-center gap-1.5">
                                        <CardTitle className="text-sm font-medium text-muted-foreground">
                                            Time you saved this month
                                        </CardTitle>
                                        <InfoTip
                                            label="Time you saved this month"
                                            text={helpText.timeSaved}
                                        />
                                    </div>
                                    <Clock3
                                        className="size-4 text-slate-brand"
                                        aria-hidden
                                    />
                                </div>
                            </CardHeader>
                            <CardContent className="pt-0">
                                <p className="text-3xl font-semibold tracking-tight">
                                    {timeSaved
                                        ? `${timeSaved.hours_display}h`
                                        : '0.0h'}
                                </p>
                                <p className="mt-1 text-sm text-muted-foreground">
                                    {timeSaved
                                        ? `≈ $${timeSaved.value_display} at $${timeSaved.hourly_rate_usd}/hr`
                                        : 'Shows after your first fix is confirmed'}
                                </p>
                                {recovered ? (
                                    <p className="mt-3 rounded-md bg-success-soft px-2.5 py-1.5 text-xs text-success-fg">
                                        <span className="inline-flex items-center gap-1.5">
                                            Paid in WHMCS (last 7 days): $
                                            {recovered.display}
                                            <InfoTip
                                                label="Paid in WHMCS (last 7 days)"
                                                text={helpText.paidInWhmcs}
                                                className="text-success-fg hover:text-success-fg"
                                            />
                                        </span>
                                    </p>
                                ) : null}
                            </CardContent>
                        </Card>
                    </Deferred>

                    <Deferred
                        data="installations"
                        fallback={
                            <Card>
                                <CardHeader className="pb-2">
                                    <CardTitle className="text-sm font-medium text-muted-foreground">
                                        My WHMCS
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="pt-0">
                                    <div className="h-20 animate-pulse rounded-md bg-muted/60" />
                                </CardContent>
                            </Card>
                        }
                    >
                        <Card>
                            <CardHeader className="pb-2">
                                <div className="flex items-start justify-between gap-2">
                                    <div className="flex items-center gap-1.5">
                                        <CardTitle className="text-sm font-medium text-muted-foreground">
                                            My WHMCS
                                        </CardTitle>
                                        <InfoTip
                                            label="Heartbeat"
                                            text={helpText.connectionBadge}
                                        />
                                    </div>
                                    <Server
                                        className="size-4 text-slate-brand"
                                        aria-hidden
                                    />
                                </div>
                            </CardHeader>
                            <CardContent
                                className="space-y-3 pt-0"
                                data-tour="connection-badge"
                            >
                                {installations.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        No installations connected yet.
                                    </p>
                                ) : (
                                    installations.slice(0, 4).map((install) => {
                                        const heartbeat = heartbeatBadge(
                                            install.heartbeat_state ??
                                                'unknown',
                                        );
                                        return (
                                            <div
                                                key={install.id}
                                                className="flex items-start justify-between gap-2"
                                            >
                                                <div className="min-w-0">
                                                    <p className="truncate text-sm font-medium">
                                                        {install.name}
                                                    </p>
                                                    <p className="mt-0.5 text-xs text-muted-foreground">
                                                        Last heartbeat{' '}
                                                        {formatDateTime(
                                                            install.last_heartbeat_at ??
                                                                null,
                                                            timezone,
                                                        )}
                                                    </p>
                                                </div>
                                                <StatusBadge
                                                    status={heartbeat.label}
                                                    tone={heartbeat.tone}
                                                />
                                            </div>
                                        );
                                    })
                                )}
                                {installations.length > 4 ? (
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        className="px-0"
                                        asChild
                                    >
                                        <Link href="/integrations">
                                            View all installations
                                        </Link>
                                    </Button>
                                ) : null}
                            </CardContent>
                        </Card>
                    </Deferred>
                </div>

                <Deferred data="installations" fallback={null}>
                    {installations.length > 1 ? (
                        <section className="rounded-lg border border-border bg-card p-5 shadow-xs">
                            <div className="flex items-center justify-between gap-3">
                                <div>
                                    <h2 className="text-sm font-semibold">
                                        All your WHMCS sites
                                    </h2>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        Which site needs help first.
                                    </p>
                                </div>
                                <Button variant="ghost" size="sm" asChild>
                                    <Link href="/integrations">Manage</Link>
                                </Button>
                            </div>
                            <div className="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                                {installations.map((install) => (
                                    <div
                                        key={install.id}
                                        className="rounded-md border border-border bg-surface/40 px-3 py-3"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <p className="truncate text-sm font-medium">
                                                {install.name}
                                            </p>
                                            <StatusBadge
                                                status={install.status}
                                            />
                                        </div>
                                        <p className="mt-2 text-xs text-muted-foreground">
                                            {install.open_findings} active
                                            findings · {install.runs_count} runs
                                        </p>
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            Last seen{' '}
                                            {formatDateTime(
                                                install.last_seen_at,
                                                timezone,
                                            )}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </section>
                    ) : null}
                </Deferred>

                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <StatCard
                        label="Connected WHMCS"
                        value={stats.active_integrations}
                        description="Connected WHMCS installations"
                        icon={Server}
                    />
                    <StatCard
                        label="Health checks"
                        value={stats.total_runs}
                        description="Each check of your WHMCS"
                        icon={Activity}
                    />
                    <StatCard
                        label="Issues to fix"
                        value={stats.open_findings}
                        description="Problems waiting for you"
                        icon={AlertTriangle}
                    />
                    <StatCard
                        label="Fixes waiting for you"
                        value={stats.awaiting_safe_actions ?? 0}
                        description="Approved fixes waiting in WHMCS"
                        icon={ShieldAlert}
                    />
                    <StatCard
                        label="Fixed, checking again"
                        value={stats.needs_recheck ?? 0}
                        description="Waiting for proof the fix worked"
                        icon={ShieldAlert}
                    />
                </div>

                <div className="grid gap-4 xl:grid-cols-3">
                    <Card className="xl:col-span-2">
                        <CardHeader>
                            <div>
                                <CardTitle>Recent health checks</CardTitle>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    Each row is one check of your WHMCS.
                                </p>
                            </div>
                            <Button variant="ghost" size="sm" asChild>
                                <Link href="/diagnostic-runs">
                                    View all
                                    <ArrowUpRight
                                        className="size-4"
                                        aria-hidden
                                    />
                                </Link>
                            </Button>
                        </CardHeader>
                        <CardContent className="p-0">
                            {latestRuns.length === 0 ? (
                                <EmptyState
                                    className="rounded-none border-0 border-t border-dashed"
                                    icon={Activity}
                                    title="No operations yet"
                                    description="Download the addon, create a connection, set up the WHMCS cron, then press Run diagnostics once in WHMCS."
                                    action={
                                        <Button size="sm" asChild>
                                            <Link href="/whmcs-addon/setup">
                                                Connect WHMCS
                                            </Link>
                                        </Button>
                                    }
                                />
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="w-full text-left text-sm">
                                        <caption className="sr-only">
                                            Recent health checks
                                        </caption>
                                        <thead className="border-b border-border bg-surface text-xs font-medium text-muted-foreground">
                                            <tr>
                                                <th
                                                    scope="col"
                                                    className="h-9 px-4"
                                                >
                                                    Site
                                                </th>
                                                <th
                                                    scope="col"
                                                    className="h-9 px-4"
                                                >
                                                    WHMCS version
                                                </th>
                                                <th
                                                    scope="col"
                                                    className="h-9 px-4"
                                                >
                                                    Checked
                                                </th>
                                                <th
                                                    scope="col"
                                                    className="h-9 px-4"
                                                >
                                                    Issues
                                                </th>
                                                <th
                                                    scope="col"
                                                    className="h-9 px-4"
                                                >
                                                    Result
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {latestRuns.map((run) => (
                                                <tr
                                                    key={run.id}
                                                    className="h-11 border-b border-border last:border-0 hover:bg-surface/70"
                                                >
                                                    <td className="px-4 font-medium">
                                                        <Link
                                                            href={`/diagnostic-runs/${run.id}`}
                                                            className="hover:underline"
                                                        >
                                                            {
                                                                run.integration_name
                                                            }
                                                        </Link>
                                                    </td>
                                                    <td className="px-4 text-muted-foreground">
                                                        {run.whmcs_version}
                                                    </td>
                                                    <td className="px-4 text-muted-foreground">
                                                        {formatDateTime(
                                                            run.received_at,
                                                            timezone,
                                                        )}
                                                    </td>
                                                    <td className="px-4">
                                                        {run.findings_count}
                                                    </td>
                                                    <td className="px-4">
                                                        <StatusBadge
                                                            status={run.status}
                                                        />
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>At a glance</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div>
                                <p className="text-xs font-medium text-muted-foreground">
                                    Issues to fix
                                </p>
                                <div className="mt-1 flex items-center gap-2">
                                    <StatusBadge status="open" tone="warning" />
                                    <span className="text-sm tabular-nums">
                                        {stats.open_findings}
                                    </span>
                                </div>
                                {stats.open_findings > 0 ? (
                                    <Button
                                        variant="link"
                                        className="mt-2 h-auto px-0"
                                        asChild
                                    >
                                        <Link href="/fix-center">
                                            See what to fix
                                        </Link>
                                    </Button>
                                ) : health?.last_scan_clean ? (
                                    <p className="mt-2 text-xs text-success-fg">
                                        All clear. Your last check found no
                                        problems.
                                    </p>
                                ) : (
                                    <p className="mt-2 text-xs text-muted-foreground">
                                        No open findings yet.
                                    </p>
                                )}
                            </div>
                            <div className="border-t border-border pt-4">
                                <p className="text-xs font-medium text-muted-foreground">
                                    Integration status
                                </p>
                                <p className="mt-1 text-sm">
                                    {stats.active_integrations > 0
                                        ? `${stats.active_integrations} active integration${stats.active_integrations === 1 ? '' : 's'}`
                                        : 'No active integrations'}
                                </p>
                                <Button
                                    variant="link"
                                    className="mt-1 h-auto px-0"
                                    asChild
                                >
                                    <Link href="/integrations">
                                        Manage integrations
                                    </Link>
                                </Button>
                            </div>
                            {tenantId ? (
                                <div className="border-t border-border pt-4">
                                    <p className="text-xs font-medium text-muted-foreground">
                                        Plan & usage
                                    </p>
                                    <p className="mt-1 text-sm text-muted-foreground">
                                        Review entitlements, invoices, and
                                        billing details for this workspace.
                                    </p>
                                    <Button
                                        variant="link"
                                        className="mt-1 h-auto px-0"
                                        asChild
                                    >
                                        <Link
                                            href={`/tenants/${tenantId}/billing`}
                                        >
                                            Plan and billing
                                        </Link>
                                    </Button>
                                </div>
                            ) : null}
                        </CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <div>
                            <CardTitle>WHMCS diagnostic addon</CardTitle>
                            <p className="mt-1 text-xs text-muted-foreground">
                                Version {addon.version}. Read-only collector.
                                Needs the WHMCS system cron for heartbeats and
                                automatic checks.
                            </p>
                        </div>
                    </CardHeader>
                    <CardContent>
                        <p className="text-sm text-muted-foreground">
                            AI analysis:{' '}
                            {addon.ai_configured
                                ? 'Configured'
                                : 'API key not configured. Snapshots can still be received, but analysis will remain pending.'}
                        </p>
                        <div className="mt-4 flex flex-wrap gap-2">
                            {addon.download_available ? (
                                <Button variant="secondary" size="sm" asChild>
                                    <a href="/whmcs-addon/download">
                                        <Download
                                            className="size-4"
                                            aria-hidden
                                        />
                                        Download ZIP
                                    </a>
                                </Button>
                            ) : isPlatformOperator ? (
                                <p className="max-w-md text-sm text-muted-foreground">
                                    ZIP packaging needs PHP&apos;s{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        ext-zip
                                    </code>{' '}
                                    on this server. Enable it for local/admin
                                    downloads, then refresh.
                                </p>
                            ) : null}
                            <Button size="sm" asChild>
                                <Link href="/whmcs-addon/setup">
                                    Installation guide
                                </Link>
                            </Button>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </>
    );
}
