import CommandBlock from '@/features/anchors/components/CommandBlock.tsx'
import type { Node } from '@/types/node.ts'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { t } from '@lingui/core/macro'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import {
    IconAlertTriangle,
    IconCircleArrowUp,
    IconExternalLink,
} from '@tabler/icons-react'
import { format, formatDistanceToNow } from 'date-fns'
import { ReactNode } from 'react'

import { formatDay } from '@/lib/dates.ts'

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
 * Proxmox host whose enterprise repository has no subscription, and the rest
 * still updates.
 */
const ANCHOR_COMMAND = `apt update
apt install --only-upgrade anchor`

const PROXMOX_COMMAND = `apt update
apt dist-upgrade`

const hasUpdate = (node: Node) => !!node.pveUpdate || !!node.agentUpdate

/** Packages an admin would install. A pending restart and a missing repository aren't any. */
const countUpdates = ({ pveUpdate, agentUpdate }: Node) =>
    [
        pveUpdate?.version,
        pveUpdate?.kernelVersion,
        pveUpdate?.qemuVersion,
        agentUpdate,
    ].filter(Boolean).length

/**
 * A page of the node in Proxmox's own interface, which keeps the open one in
 * its address: the server view (0), the node, the tasks panel (4), the page.
 * One it doesn't know opens the start page.
 */
const proxmoxUrl = ({ fqdn, name }: Node, page: 'updates' | 'repositories') => {
    const address = fqdn.replace(/^\[|\]$/g, '')
    const host = address.includes(':') ? `[${address}]` : address
    const tab = page === 'updates' ? '31' : '=aptrepositories'

    return `https://${host}:8006/#v1:0:=node%2F${encodeURIComponent(name)}:4:${tab}`
}

const UpdateIcon = ({
    warning = false,
    label,
}: {
    warning?: boolean
    label: ReactNode
}) => {
    const Icon = warning ? IconAlertTriangle : IconCircleArrowUp

    return (
        <span
            className={cn(
                'inline-flex shrink-0',
                warning ? 'text-warning-text' : 'text-info-text'
            )}
        >
            <Icon aria-hidden className={'size-[15px]'} />
            <span className={'sr-only'}>{label}</span>
        </span>
    )
}

const ProxmoxIcon = ({
    update,
}: {
    update: NonNullable<Node['pveUpdate']>
}) => {
    if (!update.hasRepository) {
        return (
            <UpdateIcon
                warning
                label={<Trans>No Proxmox repository is set up</Trans>}
            />
        )
    }

    return (
        <UpdateIcon
            label={
                update.version || update.kernelVersion || update.qemuVersion ? (
                    <Trans>Update available</Trans>
                ) : (
                    <Trans>Restart pending</Trans>
                )
            }
        />
    )
}

/** "Proxmox VE 9.3.1 → 9.3.2", without the first version while Convoy doesn't know it. */
const Change = ({
    name,
    from,
    to,
}: {
    name: ReactNode
    from: string | null
    to: string
}) => (
    <span className={'wrap-anywhere'}>
        {name}{' '}
        {from && <span className={'text-muted-foreground'}>{from} → </span>}
        {to}
    </span>
)

const Warning = ({ children }: { children: ReactNode }) => (
    <p className={'text-hint text-warning-text flex items-start gap-1.5'}>
        <IconAlertTriangle
            aria-hidden
            className={'mt-[3px] size-3.5 shrink-0'}
        />
        <span>{children}</span>
    </p>
)

const Command = ({ command }: { command: string }) => {
    const { t } = useLingui()

    return (
        <div className={'flex flex-col gap-1.5'}>
            <span className={'text-hint text-muted-foreground'}>
                <Trans>Run on the node as root:</Trans>
            </span>
            <CommandBlock command={command} label={t`update command`} />
        </div>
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

/** The host's own packages: what to install, and what keeps a node from using or getting them. */
const ProxmoxUpdates = ({
    node,
    update,
}: {
    node: Node
    update: NonNullable<Node['pveUpdate']>
}) => {
    const {
        version,
        kernelVersion,
        currentKernelVersion,
        qemuVersion,
        currentQemuVersion,
        restartKernelVersion,
        packagesCount,
        hasRepository,
    } = update
    const isOutdated = !!version || !!kernelVersion || !!qemuVersion
    const checked = update.checkedAt
        ? formatDistanceToNow(new Date(update.checkedAt), { addSuffix: true })
        : null

    return (
        <UpdateSection
            title={
                <>
                    {version && (
                        <Change
                            name={'Proxmox VE'}
                            from={node.pveVersion}
                            to={version}
                        />
                    )}
                    {kernelVersion && (
                        <Change
                            name={<Trans>Kernel</Trans>}
                            from={currentKernelVersion}
                            to={kernelVersion}
                        />
                    )}
                    {qemuVersion && (
                        <Change
                            name={'QEMU'}
                            from={currentQemuVersion}
                            to={qemuVersion}
                        />
                    )}
                    {!isOutdated && restartKernelVersion && (
                        <Trans>
                            Kernel {restartKernelVersion} is installed
                        </Trans>
                    )}
                    {!isOutdated && !restartKernelVersion && 'Proxmox VE'}
                </>
            }
            detail={
                <>
                    {packagesCount > 0 && (
                        <span className={'block'}>
                            <Plural
                                value={packagesCount}
                                one={'# package to update'}
                                other={'# packages to update'}
                            />
                        </span>
                    )}
                    {checked && (
                        <span className={'block'}>
                            <Trans>Checked {checked}</Trans>
                        </span>
                    )}
                </>
            }
            link={{
                href: proxmoxUrl(
                    node,
                    hasRepository ? 'updates' : 'repositories'
                ),
                label: <Trans>Open Proxmox</Trans>,
            }}
        >
            {!hasRepository && (
                <Warning>
                    <Trans>
                        No Proxmox repository is set up, so this node gets no
                        updates. Without a subscription, use the no-subscription
                        repository.
                    </Trans>
                </Warning>
            )}
            {isOutdated && <Command command={PROXMOX_COMMAND} />}
            {(kernelVersion || restartKernelVersion) && (
                <p className={'text-hint text-muted-foreground'}>
                    {restartKernelVersion && !kernelVersion ? (
                        <Trans>
                            Restart the node to use kernel{' '}
                            {restartKernelVersion}. It runs{' '}
                            {currentKernelVersion}.
                        </Trans>
                    ) : (
                        <Trans>Restart the node to use the new kernel.</Trans>
                    )}
                </p>
            )}
        </UpdateSection>
    )
}

/** What there is to update on a node and how: Proxmox VE and its host, then Anchor. */
const NodeUpdates = ({ node }: { node: Node }) => {
    const { pveUpdate, agentUpdate, agentVersion } = node

    return (
        <div className={'divide-hairline divide-y tabular-nums'}>
            {pveUpdate && <ProxmoxUpdates node={node} update={pveUpdate} />}
            {agentUpdate && (
                <UpdateSection
                    title={
                        <Change
                            name={'Anchor'}
                            from={agentVersion}
                            to={agentUpdate.version}
                        />
                    }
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
                        <Warning>
                            <Trans>
                                {agentVersion} can’t verify the panel’s replies.
                            </Trans>
                        </Warning>
                    )}
                    <Command command={ANCHOR_COMMAND} />
                </UpdateSection>
            )}
        </div>
    )
}

/** The day the versions of a node that isn't online were last read. Null while it is. */
export const versionsAsOf = (node: Node): string | null => {
    if (node.status === 'online' || !node.lastSeenAt) return null

    const day = formatDay(new Date(node.lastSeenAt))

    return t`as of ${day}`
}

/**
 * The Version column: Proxmox VE over Anchor, each marked when there is
 * something to do about it. A node with a mark opens what that is.
 */
export const NodeVersions = ({ node }: { node: Node }) => {
    const { t } = useLingui()
    const name = isolate(node.displayName)
    const asOf = versionsAsOf(node)

    if (!node.pveVersion && !node.agentVersion) return null

    const lines = (
        <>
            {node.pveVersion && (
                <span className={'text-foreground flex items-center gap-1.5'}>
                    Proxmox VE {node.pveVersion}
                    {node.pveUpdate && <ProxmoxIcon update={node.pveUpdate} />}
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
                            warning={node.agentUpdate.isSecurityUpdate}
                            label={
                                node.agentUpdate.isSecurityUpdate ? (
                                    <Trans>Security update available</Trans>
                                ) : (
                                    <Trans>Update available</Trans>
                                )
                            }
                        />
                    )}
                </span>
            )}
            {asOf && <span className={'text-hint text-faint'}>{asOf}</span>}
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
            <PopoverContent
                align={'start'}
                aria-label={t`Updates for ${name}`}
                className={'w-[360px] gap-0 p-0'}
            >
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

    const count = countUpdates(node)
    const hasRepository = node.pveUpdate?.hasRepository ?? true
    const isWarning = !!node.agentUpdate?.isSecurityUpdate || !hasRepository
    const Icon = isWarning ? IconAlertTriangle : IconCircleArrowUp

    return (
        <button
            type={'button'}
            aria-haspopup={'dialog'}
            onClick={onClick}
            className={cn(
                'rounded-control text-hint focus-visible:shadow-focus relative inline-flex h-7 shrink-0 items-center gap-[5px] pr-2.5 pl-2 font-medium outline-none',
                // A finger's height, without a taller row.
                'after:absolute after:inset-x-0 after:-inset-y-2',
                isWarning
                    ? 'bg-warning-tint text-warning-text'
                    : 'bg-info-tint text-info-text'
            )}
        >
            <Icon aria-hidden className={'size-[15px]'} />
            {count > 0 ? (
                <Plural value={count} one={'# update'} other={'# updates'} />
            ) : hasRepository ? (
                <Trans>Restart pending</Trans>
            ) : (
                <Trans>No repository</Trans>
            )}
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
                        <Trans>Updates for {name}</Trans>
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
