<?php

namespace App\Http\Controllers\Admin;

use App\Data\Anchor\RelayData;
use App\Data\PaginationMeta;
use App\Enums\Audit\AuditEvent;
use App\Exceptions\Http\RefusedException;
use App\Facades\Audit;
use App\Http\Requests\Admin\RelayFormRequest;
use App\Models\Relay;
use App\Services\Anchor\AnchorEnrollmentService;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RelayController
{
    public function index(Request $request)
    {
        $relays = QueryBuilder::for(Relay::query())
            ->withCount('nodes')
            ->defaultSort('name')
            ->allowedFilters(['name'])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PaginationMeta::paginate($relays, RelayData::class);
    }

    public function show(Relay $relay)
    {
        return RelayData::from($relay->loadCount('nodes'));
    }

    public function store(RelayFormRequest $request)
    {
        $relay = Relay::create([
            ...$request->validated(),
            'uuid' => (string) Str::uuid(),
            'secret' => Str::random(64),
        ]);

        // The generated secret is never recorded -- it is a live credential.
        Audit::record(
            AuditEvent::ADMIN_RELAY_CREATED,
            subject: $relay,
            properties: ['name' => $relay->name],
        );

        return RelayData::from($relay->loadCount('nodes'));
    }

    public function update(RelayFormRequest $request, Relay $relay)
    {
        $relay->update($request->validated());

        Audit::record(
            AuditEvent::ADMIN_RELAY_UPDATED,
            subject: $relay,
            properties: ['name' => $relay->name, 'changed' => $relay->getChangedAttributeNames()],
        );

        return RelayData::from($relay->loadCount('nodes'));
    }

    public function enrollment(Relay $relay, AnchorEnrollmentService $enrollment)
    {
        $details = $enrollment->issue($relay);

        // Enrolling rotates the secret, so this both grants access and revokes
        // the previous one. The issued secret itself is never recorded.
        Audit::record(
            AuditEvent::ADMIN_ANCHOR_ENROLLMENT_ROTATED,
            subject: $relay,
            properties: ['name' => $relay->name],
        );

        return $details;
    }

    public function destroy(Relay $relay)
    {
        // It would enroll itself again on the next restart of the stack.
        if ($relay->bundled) {
            throw RefusedException::badRequest('relay_bundled', __('The bundled relay is part of the panel install. Clear CONVOY_RELAY_TOKEN and remove the relay container to turn it off.'));
        }

        $relay->loadCount('nodes');

        if ($relay->nodes_count > 0) {
            throw RefusedException::badRequest('relay_in_use', __('Move these nodes off this relay before deleting it.'));
        }

        // Without a relay the browser would go to the node, whose certificate it refuses.
        if ($relay->usedByCount() > 0) {
            throw RefusedException::badRequest('relay_in_use', __('Nodes without a relay of their own use this one. Choose another default relay in Settings first.'));
        }

        $name = $relay->name;

        $relay->delete();

        Audit::record(AuditEvent::ADMIN_RELAY_DELETED, subject: $relay, properties: ['name' => $name]);

        return response()->noContent();
    }
}
