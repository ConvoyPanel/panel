import { AddressBlockGroup } from '@/types/address-block-group.ts'
import { Link } from '@tanstack/react-router'

/** A block group's name as the link to its page, styled like the Servers list's names. */
const BlockGroupName = ({ group }: { group: AddressBlockGroup }) => (
    <span className={'flex min-w-0 items-center gap-2'}>
        <Link
            className={
                'text-foreground min-w-0 truncate font-medium underline-offset-4 hover:underline'
            }
            to={'/admin/ipam/$addressBlockGroupId'}
            params={{ addressBlockGroupId: String(group.id) }}
        >
            {group.name}
        </Link>
        {group.natNetwork && (
            <span className={'text-muted-foreground shrink-0'}>NAT</span>
        )}
    </span>
)

export default BlockGroupName
