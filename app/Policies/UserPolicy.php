<?php

namespace App\Policies;

use App\Enums\Admin\AdminPermission;
use App\Http\Requests\Admin\AdminRoleFormRequest;
use App\Models\AdminRole;
use App\Models\PersonalAccessToken;
use App\Models\SystemActor;
use App\Models\User;
use App\Support\Admin\AdminPermissions;
use Closure;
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
 * A full administrator has no ceiling.
 *
 * A request made with an API token is also held to the token's abilities. A token holds a
 * permission when its abilities cover every path segment the permission governs
 * ({@see AdminPermissions::grantedByToken()}), and it reaches an account or a role the same way a
 * role does. A token with full access (`*`) is the token's full administrator. An application
 * token has no role of its own, so its abilities are its only ceiling.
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
        if (! $target->isAdmin()) {
            return Response::allow();
        }

        if (! $this->fullAdministrator($actor)) {
            if ($target->is_root_admin) {
                return Response::deny(__('Only a full administrator can manage this account.'));
            }

            if (! $this->reaches($actor->hasAdminPermission(...), $target->adminRole)) {
                return Response::deny(__("This account's role has permissions yours doesn't, so you can't manage it."));
            }
        }

        if (($abilities = $this->scopedAbilities($actor)) !== null) {
            if ($target->is_root_admin) {
                return Response::deny(__('Only a token with full access can manage this account.'));
            }

            if (! $this->reaches($this->heldByToken($abilities), $target->adminRole)) {
                return Response::deny(__("This account's role has permissions this token doesn't, so it can't manage it."));
            }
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
        if (! $this->fullAdministrator($actor)) {
            if ($role->is_superadmin) {
                return Response::deny(__('Only a full administrator can assign the :role role.', ['role' => $role->name]));
            }

            if (! $this->reaches($actor->hasAdminPermission(...), $role)) {
                return Response::deny(__("The :role role has permissions yours doesn't, so you can't assign it.", ['role' => $role->name]));
            }
        }

        if (($abilities = $this->scopedAbilities($actor)) !== null) {
            if ($role->is_superadmin) {
                return Response::deny(__('Only a token with full access can assign the :role role.', ['role' => $role->name]));
            }

            if (! $this->reaches($this->heldByToken($abilities), $role)) {
                return Response::deny(__("The :role role has permissions this token doesn't, so it can't assign it.", ['role' => $role->name]));
            }
        }

        return Response::allow();
    }

    /**
     * Whether `$actor`'s role sets no ceiling. The system actor has no role, so an application
     * token's ceiling is its abilities alone.
     *
     * @phpstan-assert-if-false User $actor
     */
    private function fullAdministrator(User|SystemActor $actor): bool
    {
        return $actor instanceof SystemActor || $actor->is_root_admin;
    }

    /**
     * The abilities of the token the request came with, or null when it came with none, as a web
     * session does, or with one that has full access.
     *
     * @return list<string>|null
     */
    private function scopedAbilities(User|SystemActor $actor): ?array
    {
        $token = $actor->currentAccessToken();

        if (! $token instanceof PersonalAccessToken) {
            return null;
        }

        $abilities = $token->abilities ?? [];

        return in_array('*', $abilities, true) ? null : $abilities;
    }

    /**
     * @param  list<string>  $abilities
     * @return Closure(AdminPermission): bool
     */
    private function heldByToken(array $abilities): Closure
    {
        return fn (AdminPermission $permission): bool => AdminPermissions::grantedByToken($abilities, $permission);
    }

    /**
     * Whether `$holds` answers yes for every permission `$role` grants. A role's `manage` covers
     * `read`, and so does a token's `write`.
     *
     * @param  Closure(AdminPermission): bool  $holds
     */
    private function reaches(Closure $holds, ?AdminRole $role): bool
    {
        if ($role === null) {
            return true;
        }

        if ($role->is_superadmin) {
            return false;
        }

        foreach ($role->grantedPermissions() as $permission) {
            if (! $holds($permission)) {
                return false;
            }
        }

        return true;
    }
}
