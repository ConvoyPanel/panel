import { Trans } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'

import { Button } from '@/components/ui/Button'

/**
 * Import for a VM that a page is about. With more than one to choose from,
 * the wizard starts with its list.
 */
const ImportGuestLink = ({
    guests,
}: {
    guests: { nodeId: number; vmid: number }[]
}) => (
    <Button size={'sm'} variant={'outline'} asChild>
        <Link
            to={'/admin/servers/import'}
            search={
                guests.length === 1
                    ? { guest: `${guests[0].nodeId}:${guests[0].vmid}` }
                    : {}
            }
        >
            <Trans>Import</Trans>
        </Link>
    </Button>
)

export default ImportGuestLink
