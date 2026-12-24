import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import type { AdminPermission } from '@/features/roles/types.ts'
import type { ReactNode } from 'react'

interface Props {
    /** Given several, any of them will do. */
    permission: AdminPermission | AdminPermission[]
    /** What a role without the permission gets instead. */
    fallback?: ReactNode
    children: ReactNode
}

/** What the signed-in admin's role can use: buttons, mostly. */
const Can = ({ permission, fallback = null, children }: Props) =>
    useAdminPermission(permission) ? children : fallback

export default Can
