<?php

namespace App\Services\Servers;

use App\Data\Server\Deployments\InstallSettingsData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Models\Server;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;

/**
 * Hands a server to another account.
 *
 * The owner is one column, but other things depend on who it is: the people it is shared with,
 * what the owner filled in for an install, and where the owner's activity feed starts. Changing the column anywhere but here leaves those
 * behind.
 *
 * Nothing on the guest changes. Passwords and SSH keys the previous owner set on the server
 * itself keep working until it is reinstalled.
 */
class ServerOwnershipService
{
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly SubuserService $subusers,
    ) {}

    /**
     * Make `$owner` the server's owner. Returns false, and changes nothing, when they already are.
     *
     * The caller checks that `$owner` may own a server at all (see OwnerIsNotAGuest).
     */
    public function transfer(Server $server, User $owner): bool
    {
        if ($server->user_id === $owner->id) {
            return false;
        }

        $this->connection->transaction(function () use ($server, $owner) {
            $previous = $server->user;

            // Set before the save, because the webhook about it names the owner.
            $server->setRelation('user', $owner);
            $server->forceFill([
                'user_id' => $owner->id,
                'owner_changed_at' => now(),
            ])->save();

            // The new owner didn't share this server with anybody, and can't be expected to
            // review a list someone else made. A grant the new owner held goes too: they own it now.
            $revoked = $this->subusers->revokeAll($server);

            // What was filled in for an install that failed can hold the previous owner's licenses.
            InstallSettingsData::forget($server);

            Audit::record(
                AuditEvent::ADMIN_SERVER_OWNER_CHANGED,
                subject: $server,
                properties: array_filter([
                    'from' => $previous?->email,
                    'to' => $owner->email,
                    'subusers_revoked' => $revoked ?: null,
                ], fn ($value): bool => $value !== null),
            );
        });

        return true;
    }
}
