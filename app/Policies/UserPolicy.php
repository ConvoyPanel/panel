<?php

namespace App\Policies;

use App\Http\Requests\Admin\AdminRoleFormRequest;
use App\Models\AdminRole;
use App\Models\SystemActor;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * How far an admin reaches over other accounts: no further than its own role.
 *
 * Every write under `/users/{user}` is a way into the account it names. A new password or email,
 * a removed second factor, an invite and an SSO link all end in a session as that account, and so
 * in whatever its role holds. Pointed at a wider account, `users.manage` or `users.impersonate`
 * would hand over that account's permissions, and pointed at a Superadmin, all of them. It is the
 * same reason {@see AdminRoleFormRequest} keeps authoring roles to a full administrator.
 *
 * So a narrower admin reaches an account only when every permission the account's role grants is
 * one the admin holds too, and hands out only a role it could reach the same way. The Superadmin
 * role is never within that reach, since it also answers for permissions a later release adds.
 *
 * A full administrator has no ceiling, and neither does an application token: minting one already
 * takes `tokens.manage`, and integrations create admins through it.
 *
 * Reads aren't covered. Seeing an account isn't a way into it.
 */
class UserPolicy
{
    /**
     * Change, suspend, delete, invite or sign in as `$target`, or take one of its credentials away.
     *
     * Every write route under `/users/{user}` carries it as `can:administer,user`.
     */
    public function administer(User|SystemActor $actor, User $target): Response
    {
        if ($this->unrestricted($actor)) {
            return Response::allow();
        }

        if ($target->is_root_admin) {
            return Response::deny('Only a full administrator can manage this account.');
        }

        if ($target->isAdmin() && ! $this->reaches($actor, $target->adminRole)) {
            return Response::deny("This account's role has permissions yours doesn't, so you can't manage it.");
        }

        return Response::allow();
    }

    /**
     * Give an account `$role`, when creating it or by changing the role it holds.
     *
     * Called as `[User::class, $role]` from ResolvesAdminRole, so it lands here and not in a
     * policy for roles.
     */
    public function assignRole(User|SystemActor $actor, AdminRole $role): Response
    {
        if ($this->unrestricted($actor)) {
            return Response::allow();
        }

        if ($role->is_superadmin) {
            return Response::deny("Only a full administrator can assign the {$role->name} role.");
        }

        if (! $this->reaches($actor, $role)) {
            return Response::deny("The {$role->name} role has permissions yours doesn't, so you can't assign it.");
        }

        return Response::allow();
    }

    private function unrestricted(User|SystemActor $actor): bool
    {
        return $actor instanceof SystemActor || $actor->is_root_admin;
    }

    /** Whether `$actor` holds every permission `$role` grants, `manage` covering `read`. */
    private function reaches(User $actor, ?AdminRole $role): bool
    {
        if ($role === null) {
            return true;
        }

        if ($role->is_superadmin) {
            return false;
        }

        foreach ($role->grantedPermissions() as $permission) {
            if (! $actor->hasAdminPermission($permission)) {
                return false;
            }
        }

        return true;
    }
}
