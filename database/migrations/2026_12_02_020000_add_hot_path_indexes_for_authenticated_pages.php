<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hot-path indexes for authenticated Inertia navigations (findings continuity,
 * run history, and entitlement lookups). SQLite-safe and PostgreSQL-compatible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('diagnostic_findings', function (Blueprint $table): void {
            $table->index(
                ['fingerprint', 'created_at', 'id'],
                'diagnostic_findings_fingerprint_created_idx',
            );
            $table->index(
                ['tenant_id', 'fingerprint', 'created_at'],
                'diagnostic_findings_tenant_fingerprint_created_idx',
            );
            $table->index(
                ['diagnostic_run_id', 'fingerprint'],
                'diagnostic_findings_run_fingerprint_idx',
            );
        });

        Schema::table('diagnostic_runs', function (Blueprint $table): void {
            $table->index(
                ['tenant_id', 'integration_id', 'received_at'],
                'diagnostic_runs_tenant_integration_received_idx',
            );
            $table->index(
                ['tenant_id', 'status', 'received_at'],
                'diagnostic_runs_tenant_status_received_idx',
            );
        });

        Schema::table('tenant_subscriptions', function (Blueprint $table): void {
            $table->index(
                ['tenant_id', 'status', 'current_period_starts_at', 'current_period_ends_at'],
                'tenant_subscriptions_active_period_lookup_idx',
            );
        });

        if (Schema::hasTable('safe_action_executions')) {
            Schema::table('safe_action_executions', function (Blueprint $table): void {
                $table->index(
                    ['integration_id', 'status'],
                    'safe_action_executions_integration_status_idx',
                );
            });
        }
    }

    public function down(): void
    {
        Schema::table('diagnostic_findings', function (Blueprint $table): void {
            $table->dropIndex('diagnostic_findings_fingerprint_created_idx');
            $table->dropIndex('diagnostic_findings_tenant_fingerprint_created_idx');
            $table->dropIndex('diagnostic_findings_run_fingerprint_idx');
        });

        Schema::table('diagnostic_runs', function (Blueprint $table): void {
            $table->dropIndex('diagnostic_runs_tenant_integration_received_idx');
            $table->dropIndex('diagnostic_runs_tenant_status_received_idx');
        });

        Schema::table('tenant_subscriptions', function (Blueprint $table): void {
            $table->dropIndex('tenant_subscriptions_active_period_lookup_idx');
        });

        if (Schema::hasTable('safe_action_executions')) {
            Schema::table('safe_action_executions', function (Blueprint $table): void {
                $table->dropIndex('safe_action_executions_integration_status_idx');
            });
        }
    }
};
