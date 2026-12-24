<?php

namespace App\Http\Controllers\Admin;

use App\Data\Admin\NodeChanges\NodeChangePauseData;
use App\Data\Admin\NodeChanges\NodeComparisonData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Services\Nodes\NodeChangePause;
use App\Services\Nodes\NodeComparisonService;
use Illuminate\Http\Response;

/** Changes to nodes are paused after a backup of the panel was restored. {@see NodeChangePause} */
class NodeChangeController
{
    public function show(NodeChangePause $pause): NodeChangePauseData
    {
        return new NodeChangePauseData(
            isPaused: $pause->isActive(),
            pausedAt: $pause->since()?->toAtomString(),
            backupMadeAt: $pause->backupMadeAt()?->toAtomString(),
        );
    }

    public function comparison(NodeComparisonService $comparison): NodeComparisonData
    {
        return $comparison->compare();
    }

    /** Ends the pause. Doing it twice is fine: two admins may be looking at the same page. */
    public function resume(NodeChangePause $pause): Response
    {
        if ($pause->isActive()) {
            $backupMadeAt = $pause->backupMadeAt()?->toAtomString();

            $pause->end();

            Audit::record(AuditEvent::ADMIN_NODE_CHANGES_RESUMED, properties: array_filter(['backup_made_at' => $backupMadeAt]));
        }

        return response()->noContent();
    }
}
