import { NatNetworkRef } from '@/types/address-block-group.ts'
import { Link } from '@tanstack/react-router'

/** Which NAT network a pool was made for, linking to its node's Network page. */
const NatPoolOwner = ({ network }: { network: NatNetworkRef }) => (
    <span>
        NAT network{' '}
        <Link
            className={
                'hover:text-foreground underline-offset-4 hover:underline'
            }
            to={'/admin/nodes/$nodeId/network'}
            params={{ nodeId: String(network.nodeId) }}
        >
            {network.name}
        </Link>{' '}
        on {network.nodeName}
    </span>
)

export default NatPoolOwner
