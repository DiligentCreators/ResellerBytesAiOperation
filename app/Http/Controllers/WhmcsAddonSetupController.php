<?php

namespace App\Http\Controllers;

use App\Models\DiagnosticRun;
use App\Models\User;
use App\Models\WhmcsIntegration;
use App\Services\Ai\OpenAiConfiguration;
use App\Services\Tenancy\TenantRecordQuery;
use App\Support\WhmcsAddonPackageSigner;
use App\Support\WhmcsAddonVersion;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class WhmcsAddonSetupController extends Controller
{
    public function __invoke(WhmcsAddonPackageSigner $signer, OpenAiConfiguration $openAi): Response
    {
        $zipAvailable = class_exists(\ZipArchive::class);
        $signingConfigured = $signer->isConfigured();

        /** @var User|null $user */
        $user = Auth::user();
        $integrations = $user instanceof User
            ? app(TenantRecordQuery::class)->integrations($user)->get(['id', 'last_heartbeat_at'])
            : collect();

        $hasIntegration = $integrations->isNotEmpty();
        $hasHeartbeat = $integrations->contains(
            fn (WhmcsIntegration $integration): bool => $integration->last_heartbeat_at !== null
        );
        $integrationIds = $integrations->pluck('id');
        $hasSnapshot = $integrationIds->isNotEmpty()
            && DiagnosticRun::query()->whereIn('integration_id', $integrationIds)->exists();

        return Inertia::render('whmcs-addon/setup', [
            'addonVersion' => WhmcsAddonVersion::packaged(),
            'downloadAvailable' => $zipAvailable && $signingConfigured,
            'downloadUnavailableReason' => ! $zipAvailable
                ? 'PHP ZIP extension must be enabled by the platform before the addon can be downloaded.'
                : 'Addon download is temporarily unavailable. Contact ResellerBytes support if this continues.',
            'aiConfigured' => $openAi->isConfigured(),
            'signingFingerprint' => $signingConfigured ? $signer->fingerprint() : null,
            'hasIntegration' => $hasIntegration,
            'hasHeartbeat' => $hasHeartbeat,
            'hasSnapshot' => $hasSnapshot,
        ]);
    }
}
