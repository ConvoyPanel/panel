<?php

namespace App\Http\Controllers\Admin;

use App\Data\Server\Backup\BackupPolicyData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\BackupPolicies\BackupPolicyRequest;
use App\Models\BackupPolicy;
use App\Models\BackupPolicyOverride;
use App\Models\Node;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Panel-wide and tagged backup policies.
 *
 * Not paginated: a panel has a handful of these, and the list's filter counts
 * need all of them anyway.
 */
class BackupPolicyController
{
    public function index(Request $request)
    {
        $node = $request->integer('filter.node') ? Node::query()->findOrFail($request->integer('filter.node')) : null;

        $policies = BackupPolicy::query()
            ->when($node, fn ($query, Node $node) => $query->coveringNode($node))
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return ['data' => $policies->map(fn (BackupPolicy $policy) => BackupPolicyData::fromModel($policy))];
    }

    public function store(BackupPolicyRequest $request)
    {
        $policy = BackupPolicy::create($request->attributesForPolicy());

        Audit::record(
            AuditEvent::ADMIN_BACKUP_POLICY_CREATED,
            subject: $policy,
            properties: ['name' => $policy->name],
        );

        return BackupPolicyData::fromModel($policy);
    }

    public function show(BackupPolicy $backupPolicy)
    {
        return BackupPolicyData::fromModel($backupPolicy);
    }

    public function update(BackupPolicyRequest $request, BackupPolicy $backupPolicy)
    {
        $allowedChanges = ! $backupPolicy->clients_can_change && $request->boolean('clients_can_change');

        DB::transaction(function () use ($request, $backupPolicy, $allowedChanges) {
            $backupPolicy->update($request->attributesForPolicy());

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

        return BackupPolicyData::fromModel($backupPolicy);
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
}
