<?php

namespace App\Support;

use App\Models\SystemActor;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/** Who an answer is for. */
final class Viewer
{
    /**
     * Whether it is for staff: an admin, or an application token, which is the panel's own
     * credential. Proxmox's own words and the names of nodes and storages are only for them. An
     * admin who is signed in as a customer sees what the customer does.
     */
    public static function isStaff(): bool
    {
        // An application token authenticates as the SystemActor, not the User
        // that the typed user() implies (see AdminAuthenticate).
        /** @var User|SystemActor|null $viewer */
        $viewer = Auth::user();

        return $viewer instanceof SystemActor || ($viewer instanceof User && $viewer->isAdmin());
    }
}
