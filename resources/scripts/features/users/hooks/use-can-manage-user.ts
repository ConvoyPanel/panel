import { useUser as useCurrentUser } from '@/features/auth/api.ts'
import { useUser } from '@/features/users/api.ts'
import { canManageUser } from '@/features/users/reach.ts'

/** Whether the signed-in admin may change this account. False while either is loading. */
const useCanManageUser = (userId: number) => {
    const { data: me } = useCurrentUser()
    const { data: user } = useUser(userId)

    return user !== undefined && canManageUser(me, user)
}

export default useCanManageUser
