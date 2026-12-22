import { NatNetworkRef } from '@/types/address-block-group.ts'
import { Trans } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'

/** Which NAT network a pool was made for, linking to its node's Network page. */
const NatPoolOwner = ({ network }: { network: NatNetworkRef }) => {
    const { name, nodeName } = network

    return (
        <span>
            <Trans>
                NAT network{' '}
                <Link
                    className={
                        'hover:text-foreground underline-offset-4 hover:underline'
                    }
                    to={'/admin/nodes/$nodeId/network'}
                    params={{ nodeId: String(network.nodeId) }}
                >
                    {name}
                </Link>{' '}
                on <bdi>{nodeName}</bdi>
            </Trans>
        </span>
    )
}

export default NatPoolOwner
