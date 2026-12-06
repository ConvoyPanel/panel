import { AddressBlockGroup } from '@/types/address-block-group.ts'
import { Link } from '@tanstack/react-router'

/** A block group's name as the link to its page, styled like the Servers list's names. */
const BlockGroupName = ({ group }: { group: AddressBlockGroup }) => (
    <Link
        className={
            'text-foreground min-w-0 truncate font-medium underline-offset-4 hover:underline'
        }
        to={'/admin/ipam/$addressBlockGroupId'}
        params={{ addressBlockGroupId: String(group.id) }}
    >
        {group.name}
    </Link>
)

export default BlockGroupName
