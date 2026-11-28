<?php

use App\Models\DiagnosticRun;
use App\Models\User;
use App\Models\WhmcsIntegration;
use App\Services\Tenancy\TenantProvisioningService;
use App\Support\WhmcsAddonVersion;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::registration());
    $this->skipUnlessFortifyHas(Features::emailVerification());
});

it('exposes connect wizard progress props on the setup page', function () {
    $user = User::factory()->withTwoFactor()->create([
        'email_verified_at' => now(),
    ]);

    $tenant = app(TenantProvisioningService::class)->provisionOwnerWorkspace($user, [
        'name' => 'Wizard Co',
        'country_code' => 'US',
        'timezone' => 'UTC',
    ]);

    $this->actingAs($user)
        ->get('/whmcs-addon/setup')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('whmcs-addon/setup')
            ->where('addonVersion', WhmcsAddonVersion::packaged())
            ->where('hasIntegration', false)
            ->where('hasHeartbeat', false)
            ->where('hasSnapshot', false)
            ->has('downloadAvailable')
            ->has('signingFingerprint'));

    $integration = WhmcsIntegration::query()->create([
        'tenant_id' => $tenant->id,
        'owner_user_id' => $user->id,
        'name' => 'Primary',
        'status' => 'active',
        'secret' => bin2hex(random_bytes(32)),
        'secret_version' => 1,
        'last_heartbeat_at' => now(),
    ]);

    DiagnosticRun::query()->create([
        'tenant_id' => $tenant->id,
        'integration_id' => $integration->id,
        'snapshot_uuid' => (string) str()->uuid(),
        'schema_version' => '1.1',
        'addon_version' => '1.2.4',
        'status' => 'received',
        'collected_at' => now(),
        'received_at' => now(),
        'payload' => ['system' => ['whmcs_version' => '8.13.0']],
        'payload_sha256' => hash('sha256', 'wizard-props'),
    ]);

    $this->actingAs($user)
        ->get('/whmcs-addon/setup')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('hasIntegration', true)
            ->where('hasHeartbeat', true)
            ->where('hasSnapshot', true));
});

it('keeps connect wizard step copy and test hooks in the shared component', function () {
    $source = file_get_contents(resource_path('js/components/connect-wizard.tsx'));

    expect($source)->toContain('data-testid="connect-wizard"')
        ->and($source)->toContain('data-wizard-step')
        ->and($source)->toContain('crons/cron.php')
        ->and($source)->toContain('Check the download is genuine')
        ->and($source)->toContain('I saved the connection file')
        ->and($source)->toContain('This page updates by');
});
