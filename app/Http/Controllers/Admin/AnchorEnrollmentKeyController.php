<?php

namespace App\Http\Controllers\Admin;

use App\Data\Anchor\AnchorEnrollmentKeyData;
use App\Data\PaginationMeta;
use App\Enums\Anchor\AnchorMode;
use App\Enums\Anchor\EnrollmentKeyStatus;
use App\Enums\Audit\AuditEvent;
use App\Exceptions\Http\RefusedException;
use App\Facades\Audit;
use App\Http\Requests\Admin\StoreAnchorEnrollmentKeyRequest;
use App\Http\Requests\Admin\UpdateAnchorEnrollmentKeyRequest;
use App\Models\AnchorEnrollmentKey;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Filters\FiltersFlag;
use App\Models\User;
use App\Services\Anchor\AnchorEnrollmentKeyService;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;

class AnchorEnrollmentKeyController
{
    public function __construct(
        private AnchorEnrollmentKeyService $keys,
    ) {}

    public function index(Request $request)
    {
        $keys = QueryBuilder::for(AnchorEnrollmentKey::query())
            ->with('createdBy')
            ->defaultSort('-id')
            ->allowedFilters([
                'name',
                AllowedFilter::custom('mode', FiltersExactTyped::enum(AnchorMode::class)),
                // Status is derived from three columns and the clock, so it
                // cannot be an exact filter on one of them.
                AllowedFilter::custom('usable', new FiltersFlag(function (Builder $query, bool $isUsable) {
                    /** @var Builder<AnchorEnrollmentKey> $query */
                    return $isUsable ? $query->usable() : $query->whereNot(fn (Builder $query) => $query->usable());
                })),
            ])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PaginationMeta::paginate($keys, AnchorEnrollmentKeyData::class);
    }

    public function store(StoreAnchorEnrollmentKeyRequest $request)
    {
        $issued = $this->keys->issue(
            name: $request->string('name')->toString(),
            mode: $request->mode(),
            maxUses: $request->maxUses(),
            expiresInMinutes: $request->expiresInMinutes(),
            // An application token acts for the panel, not for a user.
            actor: $request->user() instanceof User ? $request->user() : null,
            tags: $request->tags(),
        );

        // The terms of the key are exactly what makes it dangerous, so they are
        // recorded in full. The token itself never is.
        Audit::record(
            AuditEvent::ADMIN_ANCHOR_ENROLLMENT_KEY_CREATED,
            subject: $issued->key,
            properties: [
                'name' => $issued->key->name,
                'mode' => $issued->key->mode?->value,
                'max_uses' => $issued->key->max_uses,
                'expires_at' => $issued->key->expires_at?->toIso8601String(),
                'tags' => $issued->key->tags,
            ],
        );

        return AnchorEnrollmentKeyData::fromModel($issued->key, $issued->token);
    }

    /**
     * Change the tags a key gives the nodes that enroll with it.
     *
     * Lets the enroll page show the command straight away and take tags while
     * the host is being prepared. Nodes that already enrolled keep theirs.
     */
    public function update(UpdateAnchorEnrollmentKeyRequest $request, AnchorEnrollmentKey $enrollmentKey)
    {
        if ($enrollmentKey->status() !== EnrollmentKeyStatus::ACTIVE) {
            throw RefusedException::conflict('enrollment_key_inactive', __('This enrollment key has been used up, revoked or has expired.'));
        }

        $enrollmentKey->update(['tags' => $request->tags()]);

        Audit::record(
            AuditEvent::ADMIN_ANCHOR_ENROLLMENT_KEY_UPDATED,
            subject: $enrollmentKey,
            properties: ['name' => $enrollmentKey->name, 'tags' => $enrollmentKey->tags],
        );

        return AnchorEnrollmentKeyData::fromModel($enrollmentKey->loadMissing('createdBy'));
    }

    /**
     * Withdraw a key without erasing it.
     *
     * Revoking is the remediation, so it must leave behind the record of what
     * was admitted while the key was live. Erasure is a separate, narrower
     * action -- see {@see destroy()}.
     */
    public function revoke(AnchorEnrollmentKey $enrollmentKey)
    {
        if ($enrollmentKey->revoked_at === null) {
            $enrollmentKey->update(['revoked_at' => now()]);
        }

        Audit::record(
            AuditEvent::ADMIN_ANCHOR_ENROLLMENT_KEY_REVOKED,
            subject: $enrollmentKey,
            properties: ['name' => $enrollmentKey->name, 'uses' => $enrollmentKey->uses],
        );

        return AnchorEnrollmentKeyData::fromModel($enrollmentKey->loadMissing('createdBy'));
    }

    /**
     * Housekeeping for a key that can no longer admit anything.
     *
     * Deliberately refuses an active key: allowing it would make deletion a
     * quieter synonym for revocation, and the quieter path is the one that gets
     * taken when someone would rather the incident left no roster entry.
     */
    public function destroy(AnchorEnrollmentKey $enrollmentKey)
    {
        if ($enrollmentKey->status() === EnrollmentKeyStatus::ACTIVE) {
            throw RefusedException::conflict('enrollment_key_active', __('Revoke this enrollment key before deleting it.'));
        }

        $properties = ['name' => $enrollmentKey->name, 'uses' => $enrollmentKey->uses];

        $enrollmentKey->delete();

        Audit::record(
            AuditEvent::ADMIN_ANCHOR_ENROLLMENT_KEY_DELETED,
            subject: $enrollmentKey,
            properties: $properties,
        );

        return response()->noContent();
    }
}
