import { Head, Link, usePage } from '@inertiajs/react';
import { FileArchive } from 'lucide-react';
import { ConnectWizard } from '@/components/connect-wizard';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';

type Props = {
    addonVersion: string;
    downloadAvailable: boolean;
    downloadUnavailableReason: string;
    aiConfigured: boolean;
    signingFingerprint?: string | null;
    hasIntegration: boolean;
    hasHeartbeat: boolean;
    hasSnapshot: boolean;
};

export default function WhmcsAddonSetup({
    addonVersion,
    downloadAvailable,
    downloadUnavailableReason,
    aiConfigured,
    signingFingerprint = null,
    hasIntegration,
    hasHeartbeat,
    hasSnapshot,
}: Props) {
    const { auth } = usePage().props;
    const canManage = auth.can_manage_integrations;

    return (
        <>
            <Head title="Connect WHMCS (step by step)" />
            <div className="space-y-6">
                <PageHeader
                    title="Connect WHMCS (step by step)"
                    description="5 steps: download the addon, create your connection, put the file on your server and activate the addon, add the WHMCS cron every 5 minutes, then wait for first contact. Takes about 10 minutes."
                />

                <section className="rounded-lg border border-border bg-card p-5 shadow-xs">
                    <div className="flex items-start gap-4">
                        <div className="grid size-11 place-items-center rounded-lg border border-border bg-surface shadow-xs">
                            <FileArchive
                                className="size-5 text-slate-brand"
                                aria-hidden
                            />
                        </div>
                        <div className="min-w-0 flex-1">
                            <div className="flex flex-wrap items-center gap-2">
                                <h2 className="text-sm font-semibold">
                                    ResellerBytes AI Operations for WHMCS
                                </h2>
                                <span className="inline-flex h-5 items-center rounded-md bg-muted px-1.5 text-xs font-medium text-muted-foreground ring-1 ring-border ring-inset">
                                    v{addonVersion}
                                </span>
                            </div>
                            <p className="mt-1 text-sm text-muted-foreground">
                                Works with WHMCS 8.13 and newer. Needs PHP 8.1
                                or higher. Safe: read-only, signed download.
                            </p>
                            <div className="mt-3 flex flex-wrap items-center gap-2 text-xs">
                                <span className="text-muted-foreground">
                                    AI analysis:
                                </span>
                                <StatusBadge
                                    status={
                                        aiConfigured ? 'available' : 'pending'
                                    }
                                    tone={aiConfigured ? 'success' : 'warning'}
                                />
                            </div>
                            <div className="mt-4">
                                <Button variant="secondary" size="sm" asChild>
                                    <Link href="/integrations">My WHMCS</Link>
                                </Button>
                            </div>
                        </div>
                    </div>
                </section>

                <ConnectWizard
                    addonVersion={addonVersion}
                    downloadAvailable={downloadAvailable}
                    downloadUnavailableReason={downloadUnavailableReason}
                    signingFingerprint={signingFingerprint}
                    hasIntegration={hasIntegration}
                    hasHeartbeat={hasHeartbeat}
                    hasSnapshot={hasSnapshot}
                    canManage={canManage}
                />
            </div>
        </>
    );
}
