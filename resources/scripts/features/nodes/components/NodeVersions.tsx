import CommandBlock from '@/features/anchors/components/CommandBlock.tsx'
import type { Node } from '@/types/node.ts'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import {
    IconAlertTriangle,
    IconCircleArrowUp,
    IconExternalLink,
} from '@tabler/icons-react'
import { format } from 'date-fns'
import { ReactNode } from 'react'

import { Button } from '@/components/ui/Button'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogContent,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'

/*
 * Two lines rather than one joined with `&&`: `apt update` exits non-zero on a
 * Proxmox host whose enterprise repository has no subscription, and Anchor
 * still updates.
 */
const UPDATE_COMMAND = `apt update
apt install --only-upgrade anchor`

const hasUpdate = (node: Node) => !!node.pveUpdate || !!node.agentUpdate

const proxmoxUrl = (fqdn: string) =>
    `https://${fqdn.includes(':') ? `[${fqdn}]` : fqdn}:8006`

const UpdateIcon = ({
    security = false,
    className,
}: {
    security?: boolean
    className?: string
}) => {
    const Icon = security ? IconAlertTriangle : IconCircleArrowUp

    return (
        <span
            className={cn(
                'inline-flex shrink-0',
                security ? 'text-warning-text' : 'text-info-text'
            )}
        >
            <Icon aria-hidden className={cn('size-[15px]', className)} />
            <span className={'sr-only'}>
                {security ? (
                    <Trans>Security update available</Trans>
                ) : (
                    <Trans>Update available</Trans>
                )}
            </span>
        </span>
    )
}

const UpdateSection = ({
    title,
    detail,
    link,
    children,
}: {
    title: ReactNode
    detail: ReactNode
    link: { href: string; label: ReactNode } | null
    children?: ReactNode
}) => (
    <div className={'flex flex-col gap-2.5 p-3 max-md:p-4'}>
        <div className={'flex items-center justify-between gap-3'}>
            <div className={'flex min-w-0 flex-col'}>
                <span className={'text-foreground flex flex-col font-medium'}>
                    {title}
                </span>
                {detail && (
                    <span className={'text-hint text-muted-foreground'}>
                        {detail}
                    </span>
                )}
            </div>
            {link && (
                <Button asChild variant={'outline'} size={'sm'}>
                    <a href={link.href} target={'_blank'} rel={'noreferrer'}>
                        {link.label}
                        <IconExternalLink />
                    </a>
                </Button>
            )}
        </div>
        {children}
    </div>
)

/** What there is to update on a node and how: Proxmox VE and its host, then Anchor. */
const NodeUpdates = ({ node }: { node: Node }) => {
    const { t } = useLingui()
    const { pveUpdate, agentUpdate, agentVersion } = node
    const kernelVersion = pveUpdate?.kernelVersion

    return (
        <div className={'divide-hairline divide-y tabular-nums'}>
            {pveUpdate && (
                <UpdateSection
                    title={
                        <>
                            {pveUpdate.version && (
                                <span>Proxmox VE {pveUpdate.version}</span>
                            )}
                            {pveUpdate.kernelVersion && (
                                <span>
                                    <Trans>Kernel {kernelVersion}</Trans>
                                </span>
                            )}
                            {pveUpdate.qemuVersion && (
                                <span>QEMU {pveUpdate.qemuVersion}</span>
                            )}
                        </>
                    }
                    detail={
                        <Plural
                            value={pveUpdate.packagesCount}
                            one={'# package to update'}
                            other={'# packages to update'}
                        />
                    }
                    link={{
                        href: proxmoxUrl(node.fqdn),
                        label: <Trans>Open Proxmox</Trans>,
                    }}
                />
            )}
            {agentUpdate && (
                <UpdateSection
                    title={`Anchor ${agentUpdate.version}`}
                    detail={
                        agentUpdate.releasedAt && (
                            <Trans>
                                Released{' '}
                                {format(new Date(agentUpdate.releasedAt), 'PP')}
                            </Trans>
                        )
                    }
                    link={
                        agentUpdate.releaseUrl
                            ? {
                                  href: agentUpdate.releaseUrl,
                                  label: <Trans>Release notes</Trans>,
                              }
                            : null
                    }
                >
                    {agentUpdate.isSecurityUpdate && (
                        <p
                            className={
                                'text-hint text-warning-text flex items-start gap-1.5'
                            }
                        >
                            <IconAlertTriangle
                                aria-hidden
                                className={'mt-[3px] size-3.5 shrink-0'}
                            />
                            <Trans>
                                {agentVersion} can’t verify the panel’s replies.
                            </Trans>
                        </p>
                    )}
                    <CommandBlock
                        command={UPDATE_COMMAND}
                        label={t`update command`}
                    />
                </UpdateSection>
            )}
        </div>
    )
}

/**
 * The Version column: Proxmox VE over Anchor, each marked when it has an
 * update. A node with one opens what to do about it.
 */
export const NodeVersions = ({ node }: { node: Node }) => {
    const lines = (
        <>
            {node.pveVersion && (
                <span className={'text-foreground flex items-center gap-1.5'}>
                    Proxmox VE {node.pveVersion}
                    {node.pveUpdate && <UpdateIcon />}
                </span>
            )}
            {node.agentVersion && (
                <span
                    className={
                        'text-hint text-muted-foreground flex items-center gap-1.5'
                    }
                >
                    Anchor {node.agentVersion}
                    {node.agentUpdate && (
                        <UpdateIcon
                            security={node.agentUpdate.isSecurityUpdate}
                        />
                    )}
                </span>
            )}
        </>
    )
    const stack = 'flex flex-col items-start whitespace-nowrap tabular-nums'

    if (!hasUpdate(node)) return <span className={stack}>{lines}</span>

    return (
        <Popover>
            <PopoverTrigger
                className={cn(
                    stack,
                    'rounded-control hover:bg-hover aria-expanded:bg-hover focus-visible:shadow-focus -mx-2 -my-1 px-2 py-1 text-left outline-none'
                )}
            >
                {lines}
            </PopoverTrigger>
            <PopoverContent align={'start'} className={'w-[360px] gap-0 p-0'}>
                <NodeUpdates node={node} />
            </PopoverContent>
        </Popover>
    )
}

/** On a phone's row, only for a node with an update. */
export const NodeUpdateButton = ({
    node,
    onClick,
}: {
    node: Node
    onClick: () => void
}) => {
    if (!hasUpdate(node)) return null

    const security = !!node.agentUpdate?.isSecurityUpdate
    const Icon = security ? IconAlertTriangle : IconCircleArrowUp

    return (
        <button
            type={'button'}
            aria-haspopup={'dialog'}
            onClick={onClick}
            className={cn(
                'rounded-control text-hint focus-visible:shadow-focus relative inline-flex h-7 shrink-0 items-center gap-[5px] pr-2.5 pl-2 font-medium outline-none',
                // A finger's height, without a taller row.
                'after:absolute after:inset-x-0 after:-inset-y-2',
                security
                    ? 'bg-warning-tint text-warning-text'
                    : 'bg-info-tint text-info-text'
            )}
        >
            <Icon aria-hidden className={'size-[15px]'} />
            <Trans>Update</Trans>
        </button>
    )
}

export const NodeUpdatesDialog = ({
    node,
    open,
    onClose,
}: {
    /** Kept after closing, so the sheet isn't emptied while it leaves. */
    node: Node | null
    open: boolean
    onClose: () => void
}) => {
    const name = isolate(node?.displayName ?? '')

    return (
        <ResponsiveDialog open={open} onOpenChange={next => !next && onClose()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Update {name}</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                {/* The body scrolls, which would cut the card's ring off at its top. */}
                <ResponsiveDialogBody className={'pt-px'}>
                    {node && (
                        <div className={'bg-card shadow-card rounded-[8px]'}>
                            <NodeUpdates node={node} />
                        </div>
                    )}
                </ResponsiveDialogBody>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}
