<?php

use App\Support\Database\EnumCheck;
use Illuminate\Database\Migrations\Migration;

/**
 * Holds each column the models cast to a backed enum to that enum's values, so
 * a value the code can't read is refused when it's written, not when a page
 * that reads it fails.
 *
 * Not `audit_logs.event`: the log keeps events the panel has since renamed or
 * dropped.
 */
return new class extends Migration
{
    /**
     * The values as they are today, not read from the enums: a constraint built from the live
     * enum on a fresh install would already allow a case added later, and nothing would catch
     * the installs this migration ran on before it.
     */
    private const COLUMNS = [
        'addresses.origin' => ['generated', 'imported'],
        'addresses.state' => ['available', 'assigned', 'reserved'],
        'addresses.state_reason' => ['system', 'admin', 'migration', 'conflict'],
        'anchor_enrollment_keys.mode' => ['agent', 'relay'],
        'backup_policies.compression_type' => ['none', 'lzo', 'gzip', 'zstd'],
        'backup_policies.frequency' => ['daily', 'weekly', 'monthly'],
        'backup_policies.mode' => ['snapshot', 'suspend', 'kill'],
        'backup_policy_overrides.frequency' => ['daily', 'weekly', 'monthly'],
        'backup_schedules.compression_type' => ['none', 'lzo', 'gzip', 'zstd'],
        'backup_schedules.frequency' => ['daily', 'weekly', 'monthly'],
        'backup_schedules.mode' => ['snapshot', 'suspend', 'kill'],
        'backups.error_code' => ['storage_exceeded', 'timeout', 'limit_reached', 'other'],
        'backups.trigger' => ['manual', 'schedule', 'policy'],
        'clusters.flag_reason' => ['disjoint_members'],
        'deployment_steps.progress_mode' => ['determinate', 'indeterminate'],
        'deployment_steps.status' => ['pending', 'running', 'completed', 'failed'],
        'deployments.status' => ['pending', 'running', 'completed', 'failed'],
        'deployments.type' => ['install', 'reinstall', 'import', 'migrate', 'delete'],
        'image_versions.source' => ['manual', 'url', 'registry'],
        'nodes.status' => ['online', 'unreachable', 'unknown'],
        'nodes.status_code' => ['tls_error', 'connection_refused', 'timeout', 'dns_error', 'token_invalid', 'token_missing_permissions', 'agent_unavailable', 'proxmox_unreachable', 'other'],
        'personal_access_tokens.type' => ['account', 'application'],
        'port_forwards.protocol' => ['tcp', 'udp', 'both'],
        'provisioning_runs.status' => ['pending', 'succeeded', 'failed', 'timed_out', 'cancelled'],
        'servers.flag_reason' => ['duplicate_vmid', 'unregistered_node', 'identity_mismatch', 'missing_bridge', 'unreachable_addresses'],
        'servers.lifecycle' => ['ready', 'deferred_os_selection', 'installing', 'install_failed', 'restoring_backup', 'migrating', 'migration_failed', 'deleting', 'deletion_failed'],
        'users.type' => ['standard', 'guest'],
        'webhook_deliveries.status' => ['pending', 'succeeded', 'failed'],
    ];

    public function up(): void
    {
        EnumCheck::assertNoStrays(self::COLUMNS);

        foreach (self::COLUMNS as $key => $values) {
            [$table, $column] = explode('.', $key, 2);
            EnumCheck::sync($table, $column, $values);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::COLUMNS) as $key) {
            [$table, $column] = explode('.', $key, 2);
            EnumCheck::drop($table, $column);
        }
    }
};
