import type { AdminPermission, AdminRole } from '@/features/roles/types.ts'
import type { AuthenticatedUser, BaseUser } from '@/types/user.ts'

/*
 * Mirrors App\Policies\UserPolicy, so the admin screens don't offer what the API refuses. A
 * narrower admin reaches an account, or hands out a role, only when it holds every permission the
 * role grants, and never the Superadmin role. A Superadmin reaches everything.
 */

/** `manage` covers `read` on the same resource, as AdminPermission::satisfies() does. */
export const holdsPermission = (
    held: AdminPermission[],
    permission: AdminPermission
) =>
    held.includes(permission) ||
    (permission.endsWith('.read') &&
        held.includes(
            permission.replace(/\.read$/, '.manage') as AdminPermission
        ))

export const canAssignRole = (
    me: AuthenticatedUser | undefined,
    role: AdminRole
) =>
    me !== undefined &&
    (me.isRootAdmin ||
        (!role.isSuperadmin &&
            role.permissions.every(permission =>
                holdsPermission(me.adminPermissions, permission)
            )))

export const canManageUser = (
    me: AuthenticatedUser | undefined,
    user: Pick<BaseUser, 'isRootAdmin' | 'adminRole'>
) =>
    me !== undefined &&
    (me.isRootAdmin ||
        (holdsPermission(me.adminPermissions, 'users.manage') &&
            !user.isRootAdmin &&
            (user.adminRole === null || canAssignRole(me, user.adminRole))))
