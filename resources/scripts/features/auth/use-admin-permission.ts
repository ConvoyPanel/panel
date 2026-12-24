import { useUser } from '@/features/auth/api.ts'
import type { AdminPermission } from '@/features/roles/types.ts'
import { holdsPermission } from '@/features/users/reach.ts'

/**
 * Whether the signed-in admin's role has a permission, so a screen doesn't
 * offer what the API refuses. The API checks it again.
 */
const useAdminPermission = (permission: AdminPermission): boolean => {
    const { data: user } = useUser()

    return holdsPermission(user?.adminPermissions ?? [], permission)
}

export default useAdminPermission
