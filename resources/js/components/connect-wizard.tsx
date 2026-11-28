import { Form, usePage } from '@inertiajs/react';
import { ArrowDownToLine, CheckCircle2, Copy } from 'lucide-react';
import { useMemo, useState } from 'react';
import { InfoTip } from '@/components/info-tip';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    deriveConnectWizardSteps,
    type ConnectWizardStepState,
} from '@/lib/connect-wizard-state';
import { helpText } from '@/lib/help-text';
import { cn } from '@/lib/utils';
import type { IntegrationCredentialsFlash } from '@/types/auth';

export type ConnectWizardProps = {
    addonVersion: string;
    downloadAvailable: boolean;
    downloadUnavailableReason?: string;
    signingFingerprint?: string | null;
    downloadUrl?: string;
    hasIntegration: boolean;
    hasHeartbeat: boolean;
    hasSnapshot: boolean;
    canManage: boolean;
    /** Optional live status panel (onboarding). */
    heartbeatPanel?: React.ReactNode;
    className?: string;
};

type StepMeta = {
    title: string;
};

const STEP_META: StepMeta[] = [
    { title: 'Download the addon' },
    { title: 'Create your connection' },
    { title: 'Put the file on your server and activate' },
    { title: 'Add the WHMCS cron every 5 minutes' },
    { title: 'Wait for first contact' },
];

function credentialsJson(credentials: IntegrationCredentialsFlash): string {
    return JSON.stringify(
        {
            integration_id: credentials.integration_id,
            secret: credentials.secret,
        },
        null,
        2,
    );
}

function StepRail({ states }: { states: ConnectWizardStepState[] }) {
    return (
        <ol
            className="mb-6 flex flex-wrap gap-2"
            aria-label="Connect WHMCS steps"
        >
            {STEP_META.map((meta, index) => {
                const state = states[index] ?? 'todo';
                const stepNumber = index + 1;

                return (
                    <li
                        key={meta.title}
                        data-wizard-step={stepNumber}
                        data-state={state}
                        className={cn(
                            'inline-flex items-center gap-2 rounded-md px-2.5 py-1.5 text-xs font-medium ring-1 ring-inset',
                            state === 'done' &&
                                'bg-success-soft text-success-fg ring-success/20',
                            state === 'current' &&
                                'bg-brand-50 text-brand ring-brand/30',
                            state === 'todo' &&
                                'bg-muted text-muted-foreground ring-border',
                        )}
                    >
                        <span className="tabular-nums">{stepNumber}</span>
                        <span className="hidden sm:inline">{meta.title}</span>
                    </li>
                );
            })}
        </ol>
    );
}

export function ConnectWizard({
    addonVersion,
    downloadAvailable,
    downloadUnavailableReason = 'Addon download is temporarily unavailable.',
    signingFingerprint = null,
    downloadUrl = '/whmcs-addon/download',
    hasIntegration,
    hasHeartbeat,
    hasSnapshot,
    canManage,
    heartbeatPanel,
    className,
}: ConnectWizardProps) {
    const { auth, flash } = usePage().props;
    const credentials = flash?.integration_credentials ?? null;
    const [credentialsSaved, setCredentialsSaved] = useState(
        () => hasIntegration && credentials === null,
    );
    const manageableTenants = (auth.tenants ?? []).filter((tenant) =>
        ['owner', 'admin'].includes(tenant.role),
    );

    const states = useMemo(
        () =>
            deriveConnectWizardSteps({
                hasIntegration,
                credentialsSaved:
                    credentialsSaved || (hasIntegration && !credentials),
                hasHeartbeat,
                hasSnapshot,
            }),
        [
            hasIntegration,
            credentialsSaved,
            credentials,
            hasHeartbeat,
            hasSnapshot,
        ],
    );

    return (
        <div
            className={cn(
                'rounded-lg border border-border bg-card p-5 shadow-xs',
                className,
            )}
            data-testid="connect-wizard"
        >
            <StepRail states={states} />

            <div className="space-y-6">
                <section data-wizard-step="1" data-state={states[0]}>
                    <h3 className="text-sm font-semibold">
                        1. Download the addon (v{addonVersion})
                    </h3>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Download the signed ZIP. It contains only the addon
                        module files, never credentials.
                    </p>
                    <div className="mt-3 flex flex-wrap gap-2">
                        {downloadAvailable ? (
                            <Button asChild size="sm">
                                <a href={downloadUrl}>
                                    <ArrowDownToLine className="size-4" />
                                    Download addon (v{addonVersion})
                                </a>
                            </Button>
                        ) : (
                            <p className="text-sm text-destructive">
                                {downloadUnavailableReason}
                            </p>
                        )}
                    </div>
                    {signingFingerprint ? (
                        <div className="mt-3 rounded-md border border-border bg-surface p-3">
                            <p className="flex items-center gap-1.5 text-xs font-medium">
                                Check the download is genuine
                                <InfoTip
                                    label="Check the download is genuine"
                                    text={helpText.downloadFingerprint}
                                />
                            </p>
                            <div className="mt-2 flex items-start gap-2">
                                <code className="min-w-0 flex-1 text-xs break-all">
                                    {signingFingerprint}
                                </code>
                                <button
                                    type="button"
                                    className="rounded-md p-2 hover:bg-card"
                                    aria-label="Copy fingerprint"
                                    onClick={() =>
                                        navigator.clipboard.writeText(
                                            signingFingerprint,
                                        )
                                    }
                                >
                                    <Copy className="size-4" />
                                </button>
                            </div>
                        </div>
                    ) : null}
                </section>

                <section data-wizard-step="2" data-state={states[1]}>
                    <h3 className="flex items-center gap-1.5 text-sm font-semibold">
                        2. Create your connection
                        <InfoTip
                            label="Connection key"
                            text={helpText.connectionKey}
                        />
                    </h3>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Name this WHMCS, create the connection, then save the
                        connection file. The connection key is shown once.
                    </p>

                    {canManage && !hasIntegration ? (
                        <Form
                            action="/integrations"
                            method="post"
                            className="mt-3 space-y-3"
                            options={{ preserveScroll: true }}
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="connect-wizard-name">
                                            Name for this WHMCS (example: Main
                                            billing)
                                        </Label>
                                        <Input
                                            id="connect-wizard-name"
                                            name="name"
                                            required
                                            maxLength={120}
                                            placeholder="Main billing"
                                        />
                                        <InputError message={errors.name} />
                                    </div>
                                    {manageableTenants.length > 1 ? (
                                        <div className="grid gap-2">
                                            <Label htmlFor="connect-wizard-tenant">
                                                Workspace
                                            </Label>
                                            <select
                                                id="connect-wizard-tenant"
                                                name="tenant_id"
                                                required
                                                className="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                                defaultValue=""
                                            >
                                                <option value="" disabled>
                                                    Select a workspace
                                                </option>
                                                {manageableTenants.map(
                                                    (tenant) => (
                                                        <option
                                                            key={tenant.id}
                                                            value={tenant.id}
                                                        >
                                                            {tenant.name}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                            <InputError
                                                message={errors.tenant_id}
                                            />
                                        </div>
                                    ) : null}
                                    {manageableTenants.length === 1 ? (
                                        <input
                                            type="hidden"
                                            name="tenant_id"
                                            value={manageableTenants[0].id}
                                        />
                                    ) : null}
                                    <Button type="submit" disabled={processing}>
                                        Create connection
                                    </Button>
                                </>
                            )}
                        </Form>
                    ) : null}

                    {credentials ? (
                        <div className="mt-3 space-y-3 rounded-md border border-warning/30 bg-warning-soft/30 p-4">
                            <div>
                                <p className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                    Connection ID
                                </p>
                                <div className="mt-1 flex items-center gap-2">
                                    <code className="min-w-0 flex-1 text-sm break-all">
                                        {credentials.integration_id}
                                    </code>
                                    <button
                                        type="button"
                                        className="rounded-md p-2 hover:bg-card"
                                        aria-label="Copy connection ID"
                                        onClick={() =>
                                            navigator.clipboard.writeText(
                                                credentials.integration_id,
                                            )
                                        }
                                    >
                                        <Copy className="size-4" />
                                    </button>
                                </div>
                            </div>
                            <div>
                                <p className="flex items-center gap-1.5 text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                    Connection key
                                    <InfoTip
                                        label="Connection key"
                                        text={helpText.connectionKey}
                                    />
                                </p>
                                <div className="mt-1 flex items-center gap-2">
                                    <code className="min-w-0 flex-1 text-sm break-all">
                                        {credentials.secret}
                                    </code>
                                    <button
                                        type="button"
                                        className="rounded-md p-2 hover:bg-card"
                                        aria-label="Copy connection key"
                                        onClick={() =>
                                            navigator.clipboard.writeText(
                                                credentials.secret,
                                            )
                                        }
                                    >
                                        <Copy className="size-4" />
                                    </button>
                                </div>
                            </div>
                            <div>
                                <p className="flex items-center gap-1.5 text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                    Connection file
                                    <InfoTip
                                        label="Connection file"
                                        text={helpText.connectionFile}
                                    />
                                </p>
                                <div className="mt-1 flex items-start gap-2">
                                    <pre className="min-w-0 flex-1 overflow-x-auto text-xs leading-5">
                                        <code>
                                            {credentialsJson(credentials)}
                                        </code>
                                    </pre>
                                    <button
                                        type="button"
                                        className="rounded-md p-2 hover:bg-card"
                                        aria-label="Copy connection file"
                                        onClick={() =>
                                            navigator.clipboard.writeText(
                                                credentialsJson(credentials),
                                            )
                                        }
                                    >
                                        <Copy className="size-4" />
                                    </button>
                                </div>
                            </div>
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={credentialsSaved}
                                    onCheckedChange={(value) =>
                                        setCredentialsSaved(value === true)
                                    }
                                />
                                I saved the connection file
                            </label>
                        </div>
                    ) : hasIntegration ? (
                        <p className="mt-3 flex items-center gap-2 text-sm text-muted-foreground">
                            <CheckCircle2 className="size-4 text-success-fg" />
                            Connection created. Use Reset connection key under
                            Advanced on My WHMCS if you need a new key.
                        </p>
                    ) : null}
                </section>

                <section data-wizard-step="3" data-state={states[2]}>
                    <h3 className="text-sm font-semibold">
                        3. Put the file on your server and activate the addon in
                        WHMCS
                    </h3>
                    <ol className="mt-2 list-decimal space-y-2 pl-5 text-sm leading-6 text-muted-foreground">
                        <li>
                            Upload and extract the ZIP into{' '}
                            <code className="rounded bg-muted px-1 text-xs">
                                modules/addons
                            </code>{' '}
                            so{' '}
                            <code className="rounded bg-muted px-1 text-xs">
                                modules/addons/resellerbytes_ai_ops/resellerbytes_ai_ops.php
                            </code>{' '}
                            exists.
                        </li>
                        <li>
                            Store the connection file outside the WHMCS web root
                            with permissions{' '}
                            <code className="rounded bg-muted px-1 text-xs">
                                0600
                            </code>
                            .
                        </li>
                        <li>
                            In WHMCS go to Configuration → System Settings →
                            Addon Modules, activate ResellerBytes AI Operations,
                            and enter only the absolute path to the connection
                            file.
                        </li>
                    </ol>
                </section>

                <section data-wizard-step="4" data-state={states[3]}>
                    <h3 className="flex items-center gap-1.5 text-sm font-semibold">
                        4. Add the WHMCS cron every 5 minutes
                        <InfoTip
                            label="Scheduled task (cron)"
                            text={helpText.scheduledTask}
                        />
                    </h3>
                    <p className="mt-1 text-sm leading-6 text-muted-foreground">
                        A WHMCS system cron running{' '}
                        <code className="rounded bg-muted px-1 text-xs">
                            crons/cron.php
                        </code>{' '}
                        via PHP CLI (for example every 5 minutes) is REQUIRED
                        for heartbeats, auto-collect and approved Safe Actions.
                        The cron user must be able to read the 0600 credentials
                        file.
                    </p>
                </section>

                <section data-wizard-step="5" data-state={states[4]}>
                    <h3 className="text-sm font-semibold">
                        5. Wait for first contact
                    </h3>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Waiting to hear from your WHMCS. This page updates by
                        itself.
                    </p>
                    {heartbeatPanel}
                    {hasHeartbeat ? (
                        <p className="mt-3 flex items-center gap-2 text-sm text-success-fg">
                            <CheckCircle2 className="size-4" />
                            We heard from your WHMCS
                            {hasSnapshot
                                ? ' and received a health check.'
                                : '. Waiting for the first health check.'}
                        </p>
                    ) : (
                        <div className="mt-3 rounded-md border border-border bg-surface p-3 text-sm text-muted-foreground">
                            <p className="font-medium text-foreground">
                                If nothing after 10 minutes, check:
                            </p>
                            <ul className="mt-2 list-disc space-y-1 pl-5">
                                <li>
                                    The addon is activated and the connection
                                    file path is correct.
                                </li>
                                <li>
                                    The connection file is mode 0600 and
                                    readable by the cron PHP user.
                                </li>
                                <li>
                                    The WHMCS system cron is running{' '}
                                    <code className="rounded bg-muted px-1 text-xs">
                                        crons/cron.php
                                    </code>{' '}
                                    every 5 minutes.
                                </li>
                            </ul>
                        </div>
                    )}
                </section>
            </div>
        </div>
    );
}
