<?php

namespace App\Support;

use App\Enums\Admin\AdminPermission;
use App\Models\SystemActor;
use App\Models\User;
use App\Support\Admin\AdminPermissions;
use App\Support\Api\Area;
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

    /**
     * Whether it is for staff, or a token of theirs, without `$permission`. An address has its
     * server in it and a key has who made it, and a role that reads addresses or keys may not be
     * one that reads servers or accounts.
     *
     * Never in the client area, where the server or the account itself was checked.
     */
    public static function isStaffWithout(AdminPermission $permission): bool
    {
        $request = request();

        return self::isStaff()
            && in_array(Area::of($request), [Area::ADMIN, Area::APPLICATION], true)
            && ! AdminPermissions::heldBy($request, $permission);
    }
}
