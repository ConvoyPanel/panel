import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import {
    describeCadence,
    formatRunTime,
} from '@/features/backup-schedules/cadence.ts'
import ScheduleMark from '@/features/backup-schedules/components/ScheduleMark.tsx'
import AppliesTo from '@/features/policies/components/AppliesTo.tsx'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconChevronRight, IconLock } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'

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
    togglePolicy,
} from '../api.ts'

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
    /** Undefined while they load. */
    policies: BackupPolicy[] | undefined
    /** What the page filters them by (`CardTable`). */
    filter?: string
    onEdit: (policy: BackupPolicy) => void
    /**
     * On a node's page, a policy that isn't about nodes is only shown: it belongs to
     * Backup policies, and the row links there instead.
     */
    readOnly?: (policy: BackupPolicy) => boolean
}

/** Backup policies as a tray (Backup policies board). */
const PolicyTable = ({ policies, filter, onEdit, readOnly }: Props) => {
    const confirm = useConfirmationStore(state => state.confirm)

    const canManage = useAdminPermission('servers.manage')

    const toggle = async (policy: BackupPolicy, isEnabled: boolean) => {
        try {
            await togglePolicy(policy.uuid, isEnabled)
        } catch (e) {
            toast.add({
                title: isEnabled
                    ? t`Couldn’t resume the policy.`
                    : t`Couldn’t pause the policy.`,
                description: getApiErrorReason(e),
                type: 'error',
            })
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
            action: () => deletePolicy(policy.uuid),
            actionError: t`Couldn’t delete the policy.`,
        })

        if (!confirmed) return

        toast.add({ title: t`Policy deleted`, type: 'success' })
        await refreshPolicies()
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
                    {!canManage || readOnly?.(policy) ? (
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
            phone: 'labeled',
            header: t`Keeps`,
            align: 'right',
            className: 'tabular-nums',
            cell: policy => policy.keep,
        },
        {
            key: 'applies',
            phone: 'labeled',
            header: t`Applies to`,
            cell: policy => <AppliesTo policy={policy} />,
        },
        {
            key: 'clients',
            phone: 'labeled',
            header: t`Customers can`,
            cell: policy => <ClientsCan policy={policy} />,
        },
        {
            key: 'last',
            phone: 'labeled',
            header: t`Last run`,
            cell: policy => <LastRun policy={policy} />,
        },
        {
            key: 'switch',
            cell: policy =>
                readOnly?.(policy) ? null : (
                    <Switch
                        checked={policy.isEnabled}
                        disabled={!canManage}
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
                    <Actions permission='servers.manage'>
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
            stackOnPhone
            caption={t`Backup policies`}
            rows={policies}
            filter={filter}
            rowKey={policy => policy.uuid}
            columns={columns}
        />
    )
}

export default PolicyTable
