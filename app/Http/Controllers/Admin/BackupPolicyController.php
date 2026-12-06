<?php

namespace App\Http\Controllers\Admin;

use App\Data\Server\Backup\BackupPolicyData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\BackupPolicies\BackupPolicyRequest;
use App\Models\BackupPolicy;
use App\Models\BackupPolicyOverride;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Panel-wide and node backup policies.
 *
 * Not paginated: a panel has a handful of these, and the list's filter counts
 * need all of them anyway.
 */
class BackupPolicyController
{
    public function index(Request $request)
    {
        $policies = BackupPolicy::query()
            ->with('nodes:id,display_name')
            ->when($request->integer('filter.node') ?: null, fn ($query, int $nodeId) => $query->coveringNode($nodeId))
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return ['data' => $policies->map(fn (BackupPolicy $policy) => BackupPolicyData::fromModel($policy))];
    }

    public function store(BackupPolicyRequest $request)
    {
        $policy = DB::transaction(function () use ($request) {
            $policy = BackupPolicy::create($request->attributesForPolicy());
            $this->syncNodes($policy, $request);

            return $policy;
        });

        Audit::record(
            AuditEvent::ADMIN_BACKUP_POLICY_CREATED,
            subject: $policy,
            properties: ['name' => $policy->name],
        );

        return BackupPolicyData::fromModel($policy->load('nodes:id,display_name'));
    }

    public function show(BackupPolicy $backupPolicy)
    {
        return BackupPolicyData::fromModel($backupPolicy->load('nodes:id,display_name'));
    }

    public function update(BackupPolicyRequest $request, BackupPolicy $backupPolicy)
    {
        $allowedChanges = ! $backupPolicy->clients_can_change && $request->boolean('clients_can_change');

        DB::transaction(function () use ($request, $backupPolicy, $allowedChanges) {
            $backupPolicy->update($request->attributesForPolicy());
            $this->syncNodes($backupPolicy, $request);

            // Client times kept from before the permission was taken away have
            // gone stale while nothing honoured them. Count them on from now, or
            // every one of them would fire the minute the admin hands it back.
            if ($allowedChanges) {
                $backupPolicy->overrides()
                    ->whereNotNull('frequency')
                    ->get()
                    ->each(fn (BackupPolicyOverride $override) => $override->forceFill([
                        'next_run_at' => $override->cadence()->nextAfter(CarbonImmutable::now()),
                    ])->save());
            }
        });

        Audit::record(
            AuditEvent::ADMIN_BACKUP_POLICY_UPDATED,
            subject: $backupPolicy,
            properties: ['name' => $backupPolicy->name, 'changed' => $backupPolicy->getChangedAttributeNames()],
        );

        return BackupPolicyData::fromModel($backupPolicy->load('nodes:id,display_name'));
    }

    /**
     * Backups the policy took stay where they are, like a deleted schedule's.
     */
    public function destroy(BackupPolicy $backupPolicy): Response
    {
        $name = $backupPolicy->name;

        $backupPolicy->delete();

        Audit::record(
            AuditEvent::ADMIN_BACKUP_POLICY_DELETED,
            subject: $backupPolicy,
            properties: ['name' => $name],
        );

        return response()->noContent();
    }

    private function syncNodes(BackupPolicy $policy, BackupPolicyRequest $request): void
    {
        if ($policy->applies_to_all_nodes) {
            $policy->nodes()->detach();

            return;
        }

        if ($request->has('node_ids')) {
            $policy->nodes()->sync($request->validated('node_ids'));
        }
    }
}
