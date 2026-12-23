<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\Servers\UpdateServerTagsRequest;
use App\Models\Server;
use App\Services\Servers\ServerTagService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * The tags in use, and tagging several servers at once. One server's tags are
 * set with the rest of its details. Every change records
 * AuditEvent::ADMIN_SERVER_TAGS_UPDATED in {@see ServerTagService}.
 */
class ServerTagController
{
    /**
     * Every tag in use and how many servers carry it.
     */
    public function index()
    {
        return [
            'data' => DB::table('servers')
                ->selectRaw('jsonb_array_elements_text(tags) AS tag, COUNT(*) AS servers')
                ->groupBy('tag')
                ->orderBy('tag')
                ->get()
                ->map(fn (object $row) => ['tag' => $row->tag, 'serverCount' => (int) $row->servers]),
        ];
    }

    public function update(UpdateServerTagsRequest $request, ServerTagService $tags): Response
    {
        DB::transaction(fn () => $request->servers()->each(
            fn (Server $server) => $tags->set($server, $request->tagsFor($server)),
        ));

        return response()->noContent();
    }
}
