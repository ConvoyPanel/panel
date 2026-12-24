import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import type { AdminPermission } from '@/features/roles/types.ts'
import { Link } from '@tanstack/react-router'
import type { ReactNode } from 'react'

/** The records with an admin page of their own, and what opens it. */
const pages: Record<string, [path: string, permission: AdminPermission]> = {
    addressblockgroup: ['/admin/ipam', 'address-block-groups.read'],
    node: ['/admin/nodes', 'nodes.read'],
    server: ['/admin/servers', 'servers.read'],
    user: ['/admin/users', 'users.read'],
}

interface Props {
    subject: App.Data.Audit.AuditSubjectData
    children: ReactNode
}

/** What an entry is about, linked to its page while the record still exists. */
const AuditSubjectLink = ({ subject, children }: Props) => {
    const [path, permission] = pages[subject.type] ?? []
    const canOpen = useAdminPermission(permission ?? 'overview.read')

    if (!path || !canOpen || subject.id === null || subject.label === null) {
        return children
    }

    return (
        <Link
            to={`${path}/${subject.id}` as string}
            className='hover:text-foreground underline-offset-4 hover:underline'
        >
            {children}
        </Link>
    )
}

export default AuditSubjectLink
