import { useUser } from '@/features/auth/api.ts'
import type { AdminPermission } from '@/features/roles/types.ts'
import { holdsPermission } from '@/features/users/reach.ts'

/**
 * Whether the signed-in admin's role has a permission, so a screen doesn't
 * offer what the API refuses. The API checks it again. Given several, any of
 * them will do; without one there is nothing to check.
 */
const useAdminPermission = (
    permission?: AdminPermission | AdminPermission[]
): boolean => {
    const { data: user } = useUser()

    return (
        permission === undefined ||
        [permission]
            .flat()
            .some(one => holdsPermission(user?.adminPermissions ?? [], one))
    )
}

export default useAdminPermission
