import Can from '@/features/auth/components/Can.tsx'
import { nodeQueries, useEnableClusterFirewall } from '@/features/nodes/api.ts'
import type { Node } from '@/types/node.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect, useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import { NoticeLine } from '@/components/ui/Notice'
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
 * admin approves what that changes. A line for a `NoticeList`, or a red alert
 * once turning it on failed.
 */
const FirewallNotice = ({ node }: { node: Node }) => {
    const { t } = useLingui()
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
    const clusterName = node.clusterName

    if (enabling) {
        return (
            <NoticeLine>
                <Trans>The Proxmox firewall is being turned on.</Trans>
            </NoticeLine>
        )
    }

    const review = (
        <Can permission='nodes.manage'>
            <Button
                variant={'outline'}
                size={'sm'}
                onClick={() => setOpen(true)}
            >
                <Trans>Review</Trans>
            </Button>
        </Can>
    )

    return (
        <>
            {node.clusterFirewallError ? (
                <Alert variant={'destructive'}>
                    <AlertTitle>
                        <Trans>Couldn't turn on the firewall</Trans>
                    </AlertTitle>
                    <AlertDescription>
                        {node.clusterFirewallError}
                    </AlertDescription>
                    <AlertAction>{review}</AlertAction>
                </Alert>
            ) : (
                <NoticeLine action={review}>
                    <Trans>
                        Server firewall rules and address filtering don't apply
                        until the Proxmox firewall is on.
                    </Trans>
                </NoticeLine>
            )}

            <ResponsiveDialog open={open} onOpenChange={setOpen}>
                <ResponsiveDialogContent>
                    <ResponsiveDialogHeader>
                        <ResponsiveDialogTitle>
                            <Trans>Turn on the Proxmox firewall?</Trans>
                        </ResponsiveDialogTitle>
                        <ResponsiveDialogDescription>
                            {clusterName ? (
                                <Trans>
                                    This changes every node in {clusterName}.
                                </Trans>
                            ) : (
                                <Trans>This changes this node.</Trans>
                            )}
                        </ResponsiveDialogDescription>
                    </ResponsiveDialogHeader>
                    <ResponsiveDialogBody>
                        <ol
                            className={
                                'text-foreground list-decimal space-y-2 pl-5 text-sm'
                            }
                        >
                            <li>
                                <Trans>
                                    Servers with no firewall policy get Accept,
                                    the policy their firewall page shows.
                                    Proxmox would otherwise drop their inbound
                                    traffic.
                                </Trans>
                            </li>
                            <li>
                                <Trans>
                                    Host firewalls nobody has configured are set
                                    off, so SSH, the Proxmox web interface and
                                    Anchor stay reachable.
                                </Trans>
                            </li>
                            <li>
                                <Trans>
                                    The datacenter firewall is turned on. Server
                                    rules, policies and address filtering then
                                    apply.
                                </Trans>
                            </li>
                        </ol>
                    </ResponsiveDialogBody>
                    <ResponsiveDialogFooter className={'mt-4'}>
                        <ResponsiveDialogClose
                            render={
                                <Button variant={'ghost'} type={'button'}>
                                    <Trans>Cancel</Trans>
                                </Button>
                            }
                        />
                        <Button
                            loading={enable.isPending}
                            onClick={() =>
                                enable.mutate(clusterId, {
                                    onSuccess: () => setOpen(false),
                                    onError: e =>
                                        toast.add({
                                            title: t`Couldn't turn on the firewall`,
                                            description: getApiErrorReason(e),
                                            type: 'error',
                                        }),
                                })
                            }
                        >
                            <Trans>Turn on</Trans>
                        </Button>
                    </ResponsiveDialogFooter>
                </ResponsiveDialogContent>
            </ResponsiveDialog>
        </>
    )
}

export default FirewallNotice
