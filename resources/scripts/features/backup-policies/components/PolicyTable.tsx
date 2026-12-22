import {
    describeCadence,
    formatRunTime,
} from '@/features/backup-schedules/cadence.ts'
import ScheduleMark from '@/features/backup-schedules/components/ScheduleMark.tsx'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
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

/** All nodes, or the first two tags and how many more. */
const AppliesTo = ({ policy }: { policy: BackupPolicy }) => {
    if (policy.appliesToAllNodes) {
        return (
            <span className='text-foreground flex items-center gap-2 whitespace-nowrap'>
                <IconHexagon
                    className='text-muted-foreground size-4'
                    stroke={1.75}
                    aria-hidden
                />
                <Trans>All nodes</Trans>
            </span>
        )
    }

    const shown = policy.nodeTags.slice(0, 2)
    const more = policy.nodeTags.length - shown.length

    return (
        <span className='flex min-w-0 items-center gap-1'>
            {shown.map(tag => (
                <Tag key={tag} className='text-muted-foreground'>
                    {tag}
                </Tag>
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
                <Trans>Nothing</Trans>
            </span>
        )
    }

    return (
        <span className='flex gap-1'>
            {policy.clientsCanChange && (
                <Tag>
                    <Trans>Change</Trans>
                </Tag>
            )}
            {policy.clientsCanDisable && (
                <Tag>
                    <Trans>Turn off</Trans>
                </Tag>
            )}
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
        return (
            <span className='text-faint whitespace-nowrap'>
                <Trans>Not run yet</Trans>
            </span>
        )
    }

    const when = formatRunTime(run.ranAt)

    if (run.total === 0) {
        return (
            <span className='text-faint whitespace-nowrap' title={when}>
                <Trans>No servers</Trans>
            </span>
        )
    }

    const { failed, total } = run
    const finished = total - run.running
    const [tone, label]: [StatusTone, string] =
        failed > 0
            ? ['danger', t`${failed} of ${total} failed`]
            : run.running > 0
              ? ['info', t`${finished} of ${total} done`]
              : [
                    'success',
                    plural(total, { one: '# server', other: '# servers' }),
                ]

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
                    ? t`Couldn’t resume the policy.`
                    : t`Couldn’t pause the policy.`,
                type: 'error',
            })
        } finally {
            setPending(null)
        }
    }

    const remove = async (policy: BackupPolicy) => {
        const name = isolate(policy.name)
        const confirmed = await confirm({
            title: t`Delete ${name}?`,
            description: plural(
                { count: policy.serverCount },
                {
                    one: 'It stops backing up # server. Backups it already made stay until they are deleted.',
                    other: 'It stops backing up # servers. Backups it already made stay until they are deleted.',
                }
            ),
            confirmText: t`Delete policy`,
            confirmButton: { variant: 'destructive' },
        })

        if (!confirmed) return

        try {
            await deletePolicy(policy.uuid)
            await refreshPolicies()
            toast.add({ title: t`Policy deleted`, type: 'success' })
        } catch {
            toast.add({ title: t`Couldn’t delete the policy.`, type: 'error' })
        }
    }

    const switchLabel = (policy: BackupPolicy) => {
        const name = isolate(policy.name)

        return policy.isEnabled ? t`Pause ${name}` : t`Resume ${name}`
    }

    const openLabel = (policy: BackupPolicy) => {
        const name = isolate(policy.name)

        return t`Open ${name} in Policies`
    }

    const columns: CardTableColumn<BackupPolicy>[] = [
        {
            key: 'name',
            header: t`Name`,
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
            header: t`Runs`,
            className: 'whitespace-nowrap tabular-nums',
            cell: policy => (
                <span className={cn(!policy.isEnabled && 'text-faint')}>
                    {describeCadence(policy)}
                </span>
            ),
        },
        {
            key: 'keeps',
            header: t`Keeps`,
            align: 'right',
            className: 'tabular-nums',
            cell: policy => policy.keep,
        },
        {
            key: 'applies',
            header: t`Applies to`,
            cell: policy => <AppliesTo policy={policy} />,
        },
        {
            key: 'clients',
            header: t`Clients can`,
            cell: policy => <ClientsCan policy={policy} />,
        },
        {
            key: 'last',
            header: t`Last run`,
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
                        aria-label={switchLabel(policy)}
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
                        to='/admin/policies/backups'
                        aria-label={openLabel(policy)}
                        className='text-faint hover:text-foreground hover:bg-hover -mr-2 ml-auto grid size-7 place-items-center rounded-[7px]'
                    >
                        <IconChevronRight className='size-[15px]' stroke={2} />
                    </Link>
                ) : (
                    <Actions>
                        <DropdownMenuItem onClick={() => onEdit(policy)}>
                            <Trans>Edit</Trans>
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            variant='destructive'
                            onClick={() => remove(policy)}
                        >
                            <Trans>Delete</Trans>
                        </DropdownMenuItem>
                    </Actions>
                ),
        },
    ]

    return (
        <CardTable
            caption={t`Backup policies`}
            rows={policies}
            rowKey={policy => policy.uuid}
            columns={columns}
        />
    )
}

export default PolicyTable
