import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import AppliesTo from '@/features/policies/components/AppliesTo.tsx'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { plural } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'
import {
    IconArrowDown,
    IconArrowUp,
    IconChevronRight,
    IconLock,
    IconShieldCheck,
} from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Tag } from '@/components/ui/Badge'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { Switch } from '@/components/ui/Switch'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'

import {
    type FirewallPolicy,
    deleteFirewallPolicy,
    describePolicyRule,
    refreshFirewallPolicies,
    toggleFirewallPolicy,
} from '../api.ts'

const actionStyles = {
    ACCEPT: 'text-success-text',
    DROP: 'text-danger-text',
    REJECT: 'text-danger-text',
} as const

/** The first rule, and how many more. */
const Rules = ({ policy }: { policy: FirewallPolicy }) => {
    const { t } = useLingui()
    const [first] = policy.rules
    const more = policy.rules.length - 1

    if (!first) return null

    const Arrow = first.direction === 'in' ? IconArrowDown : IconArrowUp

    return (
        <span
            className={cn(
                'flex items-center gap-1.5 whitespace-nowrap',
                !policy.isEnabled && 'text-faint'
            )}
        >
            <Arrow
                className='text-muted-foreground size-3.5'
                stroke={2}
                aria-label={first.direction === 'in' ? t`Inbound` : t`Outbound`}
            />
            <span
                className={cn(
                    'text-xs font-semibold tracking-wide',
                    policy.isEnabled && actionStyles[first.action]
                )}
            >
                {first.action}
            </span>
            <span className='font-mono text-xs'>
                {describePolicyRule(first)}
            </span>
            {more > 0 && <span className='text-faint'>+{more}</span>}
        </span>
    )
}

const ClientsCan = ({ policy }: { policy: FirewallPolicy }) => {
    const { t } = useLingui()

    if (!policy.clientsCanDisable) {
        return (
            <span className='text-faint flex items-center gap-1.5 whitespace-nowrap'>
                <IconLock className='size-3.5' stroke={2} aria-hidden />
                {t`Nothing`}
            </span>
        )
    }

    return <Tag>{t`Turn off`}</Tag>
}

/** How many servers it covers, and how many of them it skips. */
const Servers = ({ policy }: { policy: FirewallPolicy }) => {
    const { t } = useLingui()

    if (!policy.isEnabled) {
        return <span className='text-faint'>{t`Paused`}</span>
    }

    const skipped = policy.exemptServers.length + policy.turnedOffCount
    const detail = [
        policy.exemptServers.length > 0 &&
            plural(
                { count: policy.exemptServers.length },
                {
                    one: '# exempt',
                    other: '# exempt',
                }
            ),
        policy.turnedOffCount > 0 &&
            plural(
                { count: policy.turnedOffCount },
                { one: '# off', other: '# off' }
            ),
    ]
        .filter(Boolean)
        .join(' · ')

    const count = Math.max(0, policy.serverCount - skipped)

    return (
        <span className='whitespace-nowrap tabular-nums'>
            {policy.serverTags.length > 0 ? (
                <Link
                    to='/admin/servers'
                    search={{ tags: policy.serverTags.join(',') }}
                    className='underline-offset-4 hover:underline'
                >
                    {count}
                </Link>
            ) : (
                count
            )}
            {detail && <span className='text-faint'> · {detail}</span>}
        </span>
    )
}

/** The nodes that couldn't be given the latest change, and why. */
const Unapplied = ({ policy }: { policy: FirewallPolicy }) => {
    const { t } = useLingui()

    return policy.unappliedNodes.map(node => {
        const name = isolate(node.name)

        return (
            <span key={node.id} className='text-warning-text text-xs'>
                {policy.isEnabled
                    ? t`Not applied on ${name}.`
                    : t`Not turned off on ${name}.`}{' '}
                {node.error ??
                    t`The node didn’t answer. Convoy tries again when it’s back.`}
            </span>
        )
    })
}

interface Props {
    /** In the order their rules are checked. Undefined while they load. */
    policies: FirewallPolicy[] | undefined
    onEdit: (policy: FirewallPolicy) => void
    /**
     * On a node's page, a policy that isn't about nodes is only shown: it belongs to
     * Policies, and the row links there instead.
     */
    readOnly?: (policy: FirewallPolicy) => boolean
}

/** Firewall policies as a tray (Policies board, Firewall tab). */
const FirewallPolicyTable = ({ policies, onEdit, readOnly }: Props) => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(state => state.confirm)

    const canManage = useAdminPermission('servers.manage')

    const toggle = async (policy: FirewallPolicy, isEnabled: boolean) => {
        try {
            await toggleFirewallPolicy(policy.uuid, isEnabled)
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

    const remove = async (policy: FirewallPolicy) => {
        const name = isolate(policy.name)
        const confirmed = await confirm({
            title: t`Delete ${name}?`,
            description: plural(
                { count: policy.serverCount },
                {
                    one: 'Deleting this policy takes its rules off # server.',
                    other: 'Deleting this policy takes its rules off # servers.',
                }
            ),
            confirmText: t`Delete policy`,
            confirmButton: { variant: 'destructive' },
            action: () => deleteFirewallPolicy(policy.uuid),
            actionError: t`Couldn’t delete the policy.`,
        })

        if (!confirmed) return

        toast.add({ title: t`Policy deleted`, type: 'success' })
        await refreshFirewallPolicies()
    }

    const switchLabel = (policy: FirewallPolicy) => {
        const name = isolate(policy.name)

        return policy.isEnabled ? t`Pause ${name}` : t`Resume ${name}`
    }

    const openLabel = (policy: FirewallPolicy) => {
        const name = isolate(policy.name)

        return t`Open ${name} in Policies`
    }

    const columns: CardTableColumn<FirewallPolicy>[] = [
        ...(policies && policies.length > 1
            ? [
                  {
                      key: 'order',
                      header: t`Order`,
                      className: 'text-faint tabular-nums',
                      cell: (policy: FirewallPolicy) =>
                          policies.indexOf(policy) + 1,
                  },
              ]
            : []),
        {
            key: 'name',
            header: t`Name`,
            fill: true,
            className: 'max-w-0 min-w-40',
            cell: policy => (
                <span className='flex min-w-0 items-center gap-2.5'>
                    <span
                        aria-hidden
                        className={cn(
                            'grid size-6 shrink-0 place-items-center rounded-[6px] [&_svg]:size-4',
                            policy.isEnabled
                                ? 'bg-info-tint text-info-text'
                                : 'bg-hover text-muted-foreground'
                        )}
                    >
                        <IconShieldCheck stroke={1.75} />
                    </span>
                    <span className='flex min-w-0 flex-col whitespace-normal'>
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
                        <Unapplied policy={policy} />
                    </span>
                </span>
            ),
        },
        {
            key: 'rules',
            phone: 'labeled',
            header: t`Rules`,
            cell: policy => <Rules policy={policy} />,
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
            key: 'servers',
            phone: 'labeled',
            header: t`Servers`,
            cell: policy => <Servers policy={policy} />,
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
                        to='/admin/policies/firewall'
                        aria-label={openLabel(policy)}
                        className='text-faint hover:text-foreground hover:bg-hover -mr-2 ml-auto grid size-7 place-items-center rounded-[7px]'
                    >
                        <IconChevronRight className='size-[15px]' stroke={2} />
                    </Link>
                ) : (
                    <Actions permission='servers.manage'>
                        <DropdownMenuItem onClick={() => onEdit(policy)}>
                            {t`Edit`}
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            variant='destructive'
                            onClick={() => remove(policy)}
                        >
                            {t`Delete`}
                        </DropdownMenuItem>
                    </Actions>
                ),
        },
    ]

    return (
        <CardTable
            stackOnPhone
            caption={t`Firewall policies`}
            rows={policies}
            rowKey={policy => policy.uuid}
            columns={columns}
        />
    )
}

export default FirewallPolicyTable
