import { createNodeAgentEnrollment } from '@/features/anchors/api.ts'
import EnrollmentPanel from '@/features/anchors/components/EnrollmentPanel.tsx'
import InstallAnchorCard from '@/features/anchors/components/InstallAnchorCard.tsx'
import { nodeQueries } from '@/features/nodes/api.ts'
import { Node } from '@/types/node.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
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

/** Reported by an Anchor build that carries the panel's Proxmox API calls. */
const PVE_PROXY_CAPABILITY = 'pve.proxy'

const summary = (node: Node): string => {
    const version = node.agentVersion

    if (node.agentEnrolledAt === null) {
        return t`Anchor isn’t installed on this node. The panel reaches Proxmox only through Anchor, so it can’t manage this node until Anchor is installed and enrolled.`
    }

    if (!node.agentCapabilities.includes(PVE_PROXY_CAPABILITY)) {
        return version
            ? t`Anchor ${version} on this node can’t carry the panel’s Proxmox API calls. Update Anchor on the node, then run the enrollment command.`
            : t`Anchor on this node can’t carry the panel’s Proxmox API calls. Update Anchor on the node, then run the enrollment command.`
    }

    return version
        ? t`Anchor ${version} carries the panel’s Proxmox API calls to this node. Run the enrollment command again to replace its credentials.`
        : t`Anchor carries the panel’s Proxmox API calls to this node. Run the enrollment command again to replace its credentials.`
}

const EnrollmentDialog = ({
    node,
    onOpenChange,
}: {
    node: Node
    onOpenChange: (open: boolean) => void
}) => {
    // Issued once per open, when the panel below mounts.
    const [issuedAt] = useState(() => new Date().toISOString())
    const nodeName = node.name
    const enrolled =
        node.agentEnrolledAt !== null && node.agentEnrolledAt > issuedAt

    return (
        <ResponsiveDialog open onOpenChange={onOpenChange}>
            <ResponsiveDialogContent className={'sm:max-w-xl'}>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Install and enroll Anchor</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            Run both as root on <bdi>{nodeName}</bdi>. Enrolling
                            replaces Anchor’s credentials, so open consoles on
                            this node disconnect.
                        </Trans>
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                    <InstallAnchorCard />
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                <Trans>Enroll the node</Trans>
                            </CardTitle>
                        </CardHeader>
                        <EnrollmentPanel
                            subject={`${node.id}:${issuedAt}`}
                            done={enrolled}
                            waiting={<Trans>Waiting for the node</Trans>}
                            version={node.agentVersion}
                            issueToken={() =>
                                createNodeAgentEnrollment(node.id)
                            }
                            refresh={() =>
                                queryClient.invalidateQueries({
                                    queryKey: nodeQueries.detail(node.id)
                                        .queryKey,
                                })
                            }
                        />
                    </Card>
                </ResponsiveDialogBody>
                <ResponsiveDialogFooter className={'mt-2'}>
                    <ResponsiveDialogClose
                        render={
                            <Button
                                variant={enrolled ? 'default' : 'ghost'}
                                type={'button'}
                            >
                                {enrolled ? (
                                    <Trans>Done</Trans>
                                ) : (
                                    <Trans>Close</Trans>
                                )}
                            </Button>
                        }
                    />
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

/**
 * The node's agent, and the command that installs or re-keys it. A node is
 * managed only through its agent, so this is also where a node without one,
 * or with one too old, is fixed.
 */
const AnchorSection = ({ node }: { node: Node }) => {
    const [open, setOpen] = useState(false)

    return (
        <Card>
            <CardHeader>
                <CardTitle>Anchor</CardTitle>
            </CardHeader>
            <CardContent>
                <p className={'text-muted-foreground text-sm'}>
                    {summary(node)}
                </p>
            </CardContent>
            <CardFooter>
                <Button
                    type={'button'}
                    variant={'outline'}
                    onClick={() => setOpen(true)}
                >
                    <Trans>Install and enroll Anchor</Trans>
                </Button>
            </CardFooter>

            {open && <EnrollmentDialog node={node} onOpenChange={setOpen} />}
        </Card>
    )
}

export default AnchorSection
