import { useUser } from '@/features/auth/api.ts'
import { IconDownload } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'

import { buttonVariants } from '@/components/ui/Button'

/**
 * Import, beside New server on the servers list and its empty state: turns a
 * VM already on a node into a server.
 */
const ImportServerButton = () => {
    const { data: user } = useUser()

    if (!user?.adminPermissions?.includes('servers.manage')) return null

    return (
        <Link
            to={'/admin/servers/import'}
            className={buttonVariants({ variant: 'outline' })}
        >
            <IconDownload className={'size-4'} />
            Import
        </Link>
    )
}

export default ImportServerButton
