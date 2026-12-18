import { nodeQueries, useEnableClusterFirewall } from '@/features/nodes/api.ts'
import type { Node } from '@/types/node.ts'
import { useEffect, useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

/** How often the node is read again while the firewall is being turned on. */
const POLL_MS = 3000

/**
 * The datacenter firewall is off in this node's cluster, so no server firewall
 * rule, policy or address filter applies. Convoy turns it on only once an
 * admin approves what that changes.
 */
const FirewallNotice = ({ node }: { node: Node }) => {
    const [open, setOpen] = useState(false)
    const enable = useEnableClusterFirewall()
    const enabling = node.clusterFirewallEnablingAt !== null

    // The job takes a while on a cluster with many servers; follow it.
    useEffect(() => {
        if (!enabling) {
            return
        }

        const timer = setInterval(
            () =>
                queryClient.invalidateQueries({ queryKey: nodeQueries.all() }),
            POLL_MS
        )

        return () => clearInterval(timer)
    }, [enabling])

    if (node.clusterFirewallEnforced !== false || node.clusterId === null) {
        return null
    }

    const clusterId = node.clusterId
    const scope = node.clusterName
        ? `every node in ${node.clusterName}`
        : 'this node'

    if (enabling) {
        return (
            <Alert variant={'info'}>
                <AlertTitle>Turning on the firewall</AlertTitle>
            </Alert>
        )
    }

    return (
        <>
            <Alert
                variant={node.clusterFirewallError ? 'destructive' : 'warning'}
            >
                <AlertTitle>
                    {node.clusterFirewallError
                        ? "Couldn't turn on the firewall"
                        : 'Firewall not enforced'}
                </AlertTitle>
                <AlertDescription>
                    {node.clusterFirewallError ??
                        "Server firewall rules and address filtering don't apply until the Proxmox firewall is on."}
                </AlertDescription>
                <AlertAction>
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        onClick={() => setOpen(true)}
                    >
                        Review
                    </Button>
                </AlertAction>
            </Alert>

            <ResponsiveDialog open={open} onOpenChange={setOpen}>
                <ResponsiveDialogContent>
                    <ResponsiveDialogHeader>
                        <ResponsiveDialogTitle>
                            Turn on the Proxmox firewall?
                        </ResponsiveDialogTitle>
                        <ResponsiveDialogDescription>
                            This changes {scope}.
                        </ResponsiveDialogDescription>
                    </ResponsiveDialogHeader>
                    <ResponsiveDialogBody>
                        <ol
                            className={
                                'text-foreground list-decimal space-y-2 pl-5 text-sm'
                            }
                        >
                            <li>
                                Servers with no firewall policy get Accept, the
                                policy their firewall page shows. Proxmox would
                                otherwise drop their inbound traffic.
                            </li>
                            <li>
                                Host firewalls nobody has configured are set
                                off, so SSH, the Proxmox web interface and
                                Anchor stay reachable.
                            </li>
                            <li>
                                The datacenter firewall is turned on. Server
                                rules, policies and address filtering then
                                apply.
                            </li>
                        </ol>
                    </ResponsiveDialogBody>
                    <ResponsiveDialogFooter className={'mt-4'}>
                        <ResponsiveDialogClose
                            render={
                                <Button variant={'ghost'} type={'button'}>
                                    Cancel
                                </Button>
                            }
                        />
                        <Button
                            loading={enable.isPending}
                            onClick={() =>
                                enable.mutate(clusterId, {
                                    onSuccess: () => setOpen(false),
                                    onError: () =>
                                        toast.add({
                                            title: "Couldn't turn on the firewall",
                                            type: 'error',
                                        }),
                                })
                            }
                        >
                            Turn on
                        </Button>
                    </ResponsiveDialogFooter>
                </ResponsiveDialogContent>
            </ResponsiveDialog>
        </>
    )
}

export default FirewallNotice
