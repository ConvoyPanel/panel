import Can from '@/features/auth/components/Can.tsx'
import BlockAccessDialog from '@/features/nodes/components/Network/BlockAccessDialog.tsx'
import { useNetworkInterfaces } from '@/features/nodes/network-interfaces/api.ts'
import { NetworkInterface, NodeAccess } from '@/types/network-interface.ts'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import { NoticeLine } from '@/components/ui/Notice'

const Name = ({ children }: { children: string }) => (
    <span className={'normal-nums'}>{children}</span>
)

/** One bridge, with the button that closes it. */
const Notice = ({
    networkInterface: { name },
    access,
    onOpen,
}: {
    networkInterface: NetworkInterface
    access: NodeAccess
    onOpen: () => void
}) => {
    const { error, tailnetRule, waitingServersCount } = access
    const isWaiting = access.state === 'waiting' && waitingServersCount > 0

    return (
        <NoticeLine
            action={
                <Can permission='nodes.manage'>
                    <Button variant={'outline'} size={'sm'} onClick={onOpen}>
                        {isWaiting ? (
                            <Trans>Show servers</Trans>
                        ) : access.state === 'failed' ? (
                            <Trans>Try again</Trans>
                        ) : (
                            <Trans>Block access</Trans>
                        )}
                    </Button>
                </Can>
            }
        >
            {access.state === 'failed' ? (
                <Trans>
                    Anchor couldn’t apply the settings of <Name>{name}</Name>:{' '}
                    {error}
                </Trans>
            ) : isWaiting ? (
                <>
                    <Trans>
                        Servers on <Name>{name}</Name> can reach this node.
                    </Trans>{' '}
                    <Plural
                        value={waitingServersCount}
                        one={'The block waits for # of them.'}
                        other={'The block waits for # of them.'}
                    />
                </>
            ) : tailnetRule ? (
                <Trans>
                    Servers on <Name>{name}</Name> can reach this node, and its
                    tailnet through the rule <code>{tailnetRule}</code>.
                </Trans>
            ) : (
                <Trans>
                    Servers on <Name>{name}</Name> can reach this node over SSH,
                    Proxmox and Anchor.
                </Trans>
            )}
        </NoticeLine>
    )
}

/**
 * The bridges whose servers can reach the node itself. A bridge without
 * servers isn't mentioned, and neither is one that's blocked.
 */
const NodeAccessNotices = ({ nodeId }: { nodeId: number }) => {
    const { i18n } = useLingui()
    const { data: interfaces } = useNetworkInterfaces(nodeId)
    const [openId, setOpenId] = useState<number | null>(null)
    const [isOpen, setIsOpen] = useState(false)

    const exposed = (interfaces ?? []).filter(
        ({ nodeAccess, serversCount }) =>
            serversCount > 0 &&
            nodeAccess &&
            ['open', 'waiting', 'failed'].includes(nodeAccess.state)
    )
    const [first] = exposed
    const names = new Intl.ListFormat(i18n.locale).format(
        exposed.map(item => item.name)
    )

    return (
        <>
            {exposed.length > 1 ? (
                <NoticeLine
                    action={
                        <Button asChild variant={'outline'} size={'sm'}>
                            <Link
                                to={'/admin/nodes/$nodeId/network'}
                                params={{ nodeId: String(nodeId) }}
                            >
                                <Trans>Open Network</Trans>
                            </Link>
                        </Button>
                    }
                >
                    <Trans>
                        Servers on <Name>{names}</Name> can reach this node.
                    </Trans>
                </NoticeLine>
            ) : (
                first?.nodeAccess && (
                    <Notice
                        networkInterface={first}
                        access={first.nodeAccess}
                        onOpen={() => {
                            setOpenId(first.id)
                            setIsOpen(true)
                        }}
                    />
                )
            )}
            {/* Outside the notice, which goes with the block. */}
            <BlockAccessDialog
                nodeId={nodeId}
                networkInterface={interfaces?.find(item => item.id === openId)}
                open={isOpen}
                onOpenChange={setIsOpen}
            />
        </>
    )
}

export default NodeAccessNotices
