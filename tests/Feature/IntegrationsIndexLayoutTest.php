<?php

use App\Models\User;
use App\Models\WhmcsIntegration;
use App\Services\Tenancy\TenantProvisioningService;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::registration());
    $this->skipUnlessFortifyHas(Features::emailVerification());
});

it('exposes five-column details fields on the integrations index', function () {
    $user = User::factory()->withTwoFactor()->create([
        'email_verified_at' => now(),
    ]);

    $tenant = app(TenantProvisioningService::class)->provisionOwnerWorkspace($user, [
        'name' => 'Integrations Layout Co',
        'country_code' => 'US',
        'timezone' => 'UTC',
    ]);

    WhmcsIntegration::query()->create([
        'tenant_id' => $tenant->id,
        'owner_user_id' => $user->id,
        'name' => 'Billing',
        'status' => 'active',
        'secret' => bin2hex(random_bytes(32)),
        'secret_version' => 1,
        'cron_php_version' => '8.2.0',
        'last_cron_at' => now()->subMinutes(4),
        'last_heartbeat_at' => now()->subMinutes(2),
        'addon_version' => '1.2.4',
        'auto_collect_enabled' => true,
    ]);

    $this->actingAs($user)
        ->get('/integrations')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('integrations/index')
            ->has('integrations.data', 1)
            ->where('integrations.data.0.name', 'Billing')
            ->where('integrations.data.0.addon_version', '1.2.4')
            ->where('integrations.data.0.cron_php_version', '8.2.0')
            ->where('integrations.data.0.auto_collect_enabled', true)
            ->has('integrations.data.0.last_cron_at')
            ->has('integrations.data.0.last_heartbeat_at')
            ->has('integrations.data.0.diagnostic_runs_count')
            ->has('integrations.data.0.heartbeat_state'));
});

it('keeps the details toggle and advanced sections in the integrations page', function () {
    $source = file_get_contents(resource_path('js/pages/integrations/index.tsx'));

    expect($source)->toContain('data-testid="integration-details-toggle"')
        ->and($source)->toContain('Only needed if a fix cannot be applied')
        ->and($source)->toContain('Reset connection key')
        ->and($source)->toContain('Automatic')
        ->and($source)->toContain('Online')
        ->and($source)->toContain('Waiting for first contact')
        ->and($source)->toContain('Quiet for 30 min')
        ->and($source)->toContain('Offline');
});
