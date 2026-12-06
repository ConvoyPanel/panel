import {
    describeCadence,
    formatRunTime,
} from '@/features/backup-schedules/cadence.ts'
import ScheduleMark from '@/features/backup-schedules/components/ScheduleMark.tsx'
import NodeMark from '@/features/nodes/components/NodeMark.tsx'
import { cn } from '@/utils'
import { IconChevronRight, IconHexagon, IconLock } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'
import { useState } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Tag } from '@/components/ui/Badge'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { StatusDot, type StatusTone } from '@/components/ui/Status'
import { Switch } from '@/components/ui/Switch'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'

import {
    type BackupPolicy,
    deletePolicy,
    refreshPolicies,
    updatePolicy,
} from '../api.ts'

const servers = (n: number) => `${n} ${n === 1 ? 'server' : 'servers'}`

const NodeChip = ({ name }: { name: string }) => (
    <span className='bg-hover text-foreground text-hint inline-flex h-6 items-center gap-1.5 rounded-[6px] pr-2 pl-[3px] whitespace-nowrap'>
        <NodeMark className='bg-card shadow-card' />
        {name}
    </span>
)

/** All nodes, or the first two chips and how many more. */
const AppliesTo = ({ policy }: { policy: BackupPolicy }) => {
    if (policy.appliesToAllNodes) {
        return (
            <span className='text-foreground flex items-center gap-2 whitespace-nowrap'>
                <IconHexagon
                    className='text-muted-foreground size-4'
                    stroke={1.75}
                    aria-hidden
                />
                All nodes
            </span>
        )
    }

    const shown = policy.nodes.slice(0, 2)
    const more = policy.nodes.length - shown.length

    return (
        <span className='flex min-w-0 items-center gap-1'>
            {shown.map(node => (
                <NodeChip key={node.id} name={node.name} />
            ))}
            {more > 0 && (
                <span className='text-hint text-muted-foreground pl-1 whitespace-nowrap'>
                    +{more}
                </span>
            )}
        </span>
    )
}

const ClientsCan = ({ policy }: { policy: BackupPolicy }) => {
    if (!policy.clientsCanChange && !policy.clientsCanDisable) {
        return (
            <span className='text-faint flex items-center gap-1.5 whitespace-nowrap'>
                <IconLock className='size-3.5' stroke={2} aria-hidden />
                Nothing
            </span>
        )
    }

    return (
        <span className='flex gap-1'>
            {policy.clientsCanChange && <Tag>Change</Tag>}
            {policy.clientsCanDisable && <Tag>Turn off</Tag>}
        </span>
    )
}

/**
 * How the last run went: every server backed up, some failed, or still
 * going.
 */
const LastRun = ({ policy }: { policy: BackupPolicy }) => {
    const run = policy.lastRun

    if (!run) {
        return <span className='text-faint whitespace-nowrap'>Not run yet</span>
    }

    const when = formatRunTime(run.ranAt)

    if (run.total === 0) {
        return (
            <span className='text-faint whitespace-nowrap' title={when}>
                No servers
            </span>
        )
    }

    const [tone, label]: [StatusTone, string] =
        run.failed > 0
            ? ['danger', `${run.failed} of ${run.total} failed`]
            : run.running > 0
              ? ['info', `${run.total - run.running} of ${run.total} done`]
              : ['success', servers(run.total)]

    return (
        <StatusDot
            tone={tone}
            strong={tone === 'danger'}
            title={when}
            className='whitespace-nowrap tabular-nums'
        >
            {label}
        </StatusDot>
    )
}

interface Props {
    policies: BackupPolicy[]
    onEdit: (policy: BackupPolicy) => void
    /**
     * On a node's page, panel-wide policies are only shown: they belong to
     * Backup policies, and the row links there instead.
     */
    readOnly?: (policy: BackupPolicy) => boolean
}

/** Backup policies as a tray (Backup policies board). */
const PolicyTable = ({ policies, onEdit, readOnly }: Props) => {
    const confirm = useConfirmationStore(state => state.confirm)
    const [pending, setPending] = useState<string | null>(null)

    const toggle = async (policy: BackupPolicy, isEnabled: boolean) => {
        setPending(policy.uuid)

        try {
            await updatePolicy(policy.uuid, { is_enabled: isEnabled })
            await refreshPolicies()
        } catch {
            toast.add({
                title: isEnabled
                    ? 'Couldn’t resume the policy.'
                    : 'Couldn’t pause the policy.',
                type: 'error',
            })
        } finally {
            setPending(null)
        }
    }

    const remove = async (policy: BackupPolicy) => {
        const confirmed = await confirm({
            title: `Delete ${policy.name}?`,
            description: `It stops backing up ${servers(policy.serverCount)}. Backups it already made stay until they are deleted.`,
            confirmText: 'Delete policy',
            confirmButton: { variant: 'destructive' },
        })

        if (!confirmed) return

        try {
            await deletePolicy(policy.uuid)
            await refreshPolicies()
            toast.add({ title: 'Policy deleted', type: 'success' })
        } catch {
            toast.add({ title: 'Couldn’t delete the policy.', type: 'error' })
        }
    }

    const columns: CardTableColumn<BackupPolicy>[] = [
        {
            key: 'name',
            header: 'Name',
            fill: true,
            className: 'max-w-0 min-w-40',
            cell: policy => (
                <span className='flex min-w-0 items-center gap-2.5'>
                    <ScheduleMark kind='policy' />
                    {readOnly?.(policy) ? (
                        <span className='text-foreground truncate font-medium'>
                            {policy.name}
                        </span>
                    ) : (
                        <button
                            type='button'
                            className='text-foreground truncate text-left font-medium underline-offset-4 hover:underline'
                            onClick={() => onEdit(policy)}
                        >
                            {policy.name}
                        </button>
                    )}
                </span>
            ),
        },
        {
            key: 'runs',
            header: 'Runs',
            className: 'whitespace-nowrap tabular-nums',
            cell: policy => (
                <span className={cn(!policy.isEnabled && 'text-faint')}>
                    {describeCadence(policy)}
                </span>
            ),
        },
        {
            key: 'keeps',
            header: 'Keeps',
            align: 'right',
            className: 'tabular-nums',
            cell: policy => policy.keep,
        },
        {
            key: 'applies',
            header: 'Applies to',
            cell: policy => <AppliesTo policy={policy} />,
        },
        {
            key: 'clients',
            header: 'Clients can',
            cell: policy => <ClientsCan policy={policy} />,
        },
        {
            key: 'last',
            header: 'Last run',
            cell: policy => <LastRun policy={policy} />,
        },
        {
            key: 'switch',
            cell: policy =>
                readOnly?.(policy) ? null : (
                    <Switch
                        checked={policy.isEnabled}
                        disabled={pending === policy.uuid}
                        onCheckedChange={checked => toggle(policy, checked)}
                        aria-label={`${policy.isEnabled ? 'Pause' : 'Resume'} ${policy.name}`}
                        className='align-middle'
                    />
                ),
        },
        {
            key: 'actions',
            align: 'right',
            cell: policy =>
                readOnly?.(policy) ? (
                    <Link
                        to='/admin/backup-policies'
                        aria-label={`Open ${policy.name} in Backup policies`}
                        className='text-faint hover:text-foreground hover:bg-hover -mr-2 ml-auto grid size-7 place-items-center rounded-[7px]'
                    >
                        <IconChevronRight className='size-[15px]' stroke={2} />
                    </Link>
                ) : (
                    <Actions>
                        <DropdownMenuItem onClick={() => onEdit(policy)}>
                            Edit
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            variant='destructive'
                            onClick={() => remove(policy)}
                        >
                            Delete
                        </DropdownMenuItem>
                    </Actions>
                ),
        },
    ]

    return (
        <CardTable
            caption='Backup policies'
            rows={policies}
            rowKey={policy => policy.uuid}
            columns={columns}
        />
    )
}

export default PolicyTable
