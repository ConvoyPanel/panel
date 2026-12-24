import { useNodeOptions } from '@/features/servers/components/admin/Create/pickers/NodePicker.tsx'
import { formatBytes } from '@/features/servers/storage/api.ts'
import { cn } from '@/utils'
import { getApiErrorMessage } from '@/utils/http.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg, plural } from '@lingui/core/macro'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import { IconLock } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'
import { useState } from 'react'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'
import { Badge } from '@/components/ui/Badge.tsx'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { SearchInput } from '@/components/ui/Input'
import { NoticeDot, NoticeLine } from '@/components/ui/Notice'
import { RadioGroup, RadioGroupItem } from '@/components/ui/RadioGroup'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { StatusDot, type StatusTone } from '@/components/ui/Status'

import {
    type ImportPreview,
    type ImportableGuest,
    describeBlockReason,
    useImportableGuests,
} from '../api'

// Node and VMID sit under the name: both run long (`us-southeast-2`, a
// nine-digit VMID) and truncated as columns of their own.
const COLUMNS =
    'grid grid-cols-[16px_minmax(0,1fr)_auto] items-center gap-3 @xl:grid-cols-[16px_minmax(0,1fr)_96px_170px]'

export const guestKey = (guest: { nodeId: number; vmid: number }) =>
    `${guest.nodeId}:${guest.vmid}`

export const guestName = (guest: { name: string | null; vmid: number }) =>
    guest.name ?? `VMID ${guest.vmid}`

const resources = (guest: ImportableGuest) =>
    [
        `${guest.cpuCount} vCPU`,
        formatBytes(guest.memory),
        formatBytes(guest.diskSize),
    ].join(' · ')

const powerLabels: Record<string, MessageDescriptor> = {
    running: msg`Running`,
    stopped: msg`Stopped`,
    paused: msg({ message: 'Paused', context: 'virtual machine' }),
}

/** Proxmox's `status` (running, stopped, paused) as a dot and a word. */
const powerTone = (status: string): StatusTone =>
    status === 'running'
        ? 'success'
        : status === 'stopped'
          ? 'neutral'
          : 'warning'

const matches = (guest: ImportableGuest, query: string) => {
    const needle = query.trim().toLowerCase()

    if (!needle) return true

    return [guest.name ?? '', guest.nodeName, String(guest.vmid)].some(value =>
        value.toLowerCase().includes(needle)
    )
}

const GuestRow = ({
    guest,
    selected,
}: {
    guest: ImportableGuest
    selected: boolean
}) => {
    const { i18n } = useLingui()
    const { nodeName, vmid } = guest
    const blocked = guest.blockReason !== null
    const reason =
        guest.blockReason &&
        describeBlockReason(guest.blockReason, guest.blockProperties)

    return (
        <label
            className={cn(
                COLUMNS,
                'text-muted-foreground min-h-14 px-4 py-2 tabular-nums',
                selected && 'bg-hover',
                !blocked && 'hover:bg-hover/60'
            )}
        >
            {blocked ? (
                <span
                    title={reason ?? undefined}
                    className={'text-faint grid w-4 place-items-center'}
                >
                    <IconLock className={'size-3.5'} stroke={1.9} />
                </span>
            ) : (
                <RadioGroupItem value={guestKey(guest)} />
            )}
            <span className={'flex min-w-0 flex-col'}>
                <span
                    className={cn(
                        'truncate font-medium',
                        blocked ? 'text-muted-foreground' : 'text-foreground'
                    )}
                >
                    {guestName(guest)}
                </span>
                <span className={'text-hint truncate'}>
                    <Trans>
                        {nodeName} · VMID {vmid}
                    </Trans>
                </span>
            </span>
            <span className={'justify-self-end @xl:justify-self-start'}>
                {blocked ? (
                    <Badge variant={'warning'}>{reason}</Badge>
                ) : (
                    <StatusDot
                        tone={powerTone(guest.status)}
                        className={'capitalize'}
                    >
                        {guest.status in powerLabels
                            ? i18n._(powerLabels[guest.status])
                            : guest.status}
                    </StatusDot>
                )}
            </span>
            <span className={'text-hint hidden truncate @xl:block'}>
                {resources(guest)}
            </span>
        </label>
    )
}

interface Props {
    selected: string | null
    onSelect: (guest: ImportableGuest) => void
    /** The picked guest's preview, once read. */
    preview: ImportPreview | undefined
    previewError: unknown
    onRetryPreview: () => void
}

/** Step 1: the guests on every node that aren't servers in Convoy yet. */
const GuestStep = ({
    selected,
    onSelect,
    preview,
    previewError,
    onRetryPreview,
}: Props) => {
    const { t } = useLingui()
    const { data, isPending, isError, refetch, isRefetching } =
        useImportableGuests()
    const { data: nodes } = useNodeOptions()
    const [query, setQuery] = useState('')

    const guests = data?.guests ?? []
    const unreachable = data?.unreachable ?? []
    const containerCount = data?.containerCount ?? 0
    const shown = guests.filter(guest => matches(guest, query))
    const picked = guests.find(guest => guestKey(guest) === selected)
    const pickedName = picked && guestName(picked)
    const blockReason =
        preview?.blockReason &&
        describeBlockReason(preview.blockReason, preview.blockProperties)

    if (nodes?.pagination.total === 0) {
        return (
            <Card>
                <CardContent>
                    <SimpleEmptyState
                        permission='anchors.manage'
                        illustration={'node'}
                        title={t`No nodes`}
                        description={t`Add the Proxmox host whose VMs you want to import.`}
                        action={
                            <Button asChild>
                                <Link to={'/admin/nodes/create'}>
                                    <Trans>Add node</Trans>
                                </Link>
                            </Button>
                        }
                    />
                </CardContent>
            </Card>
        )
    }

    if (data && guests.length === 0 && unreachable.length === 0) {
        return (
            <Card>
                <CardContent>
                    <SimpleEmptyState
                        illustration={'server'}
                        title={t`No guests to import`}
                        description={
                            containerCount > 0
                                ? plural(containerCount, {
                                      one: "Every VM on your nodes is already a server in Convoy. # container isn't listed: Convoy imports virtual machines only.",
                                      other: "Every VM on your nodes is already a server in Convoy. # containers aren't listed: Convoy imports virtual machines only.",
                                  })
                                : t`Every VM on your nodes is already a server in Convoy.`
                        }
                    />
                </CardContent>
            </Card>
        )
    }

    return (
        <>
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans context={'virtual machine'}>Guests</Trans>
                    </CardTitle>
                    <CardAction>
                        <SearchInput
                            className={'h-7 w-[180px] max-sm:w-[150px]'}
                            placeholder={t`Search guests`}
                            value={query}
                            onChange={event => setQuery(event.target.value)}
                        />
                    </CardAction>
                </CardHeader>
                <CardContent variant={'flush'} className={'overflow-clip'}>
                    <div
                        aria-hidden
                        className={cn(
                            COLUMNS,
                            'text-hint text-muted-foreground bg-tray/40 hidden h-9 px-4 @xl:grid'
                        )}
                    >
                        <span />
                        <span>
                            <Trans>Name</Trans>
                        </span>
                        <span>
                            <Trans>Power</Trans>
                        </span>
                        <span>
                            <Trans>Resources</Trans>
                        </span>
                    </div>
                    {isPending ? (
                        Array.from({ length: 4 }, (_, index) => (
                            <div
                                key={index}
                                className={cn(
                                    COLUMNS,
                                    'min-h-14 px-4 shadow-[inset_0_1px_0_var(--hairline)]'
                                )}
                            >
                                <Skeleton className={'size-4 rounded-full'} />
                                <Skeleton className={'h-4 w-32'} />
                                <Skeleton
                                    className={'hidden h-4 w-20 @xl:block'}
                                />
                            </div>
                        ))
                    ) : isError ? (
                        <div
                            className={
                                'flex items-center justify-between gap-4 px-4 py-3 shadow-[inset_0_1px_0_var(--hairline)]'
                            }
                        >
                            <span>
                                <Trans>Couldn't list the guests.</Trans>
                            </span>
                            <Button
                                type={'button'}
                                size={'sm'}
                                variant={'outline'}
                                onClick={() => refetch()}
                            >
                                <Trans>Retry</Trans>
                            </Button>
                        </div>
                    ) : (
                        <RadioGroup
                            aria-label={t({
                                message: 'Guest',
                                context: 'virtual machine',
                            })}
                            value={selected}
                            onValueChange={value => {
                                const guest = guests.find(
                                    item => guestKey(item) === value
                                )
                                if (guest) onSelect(guest)
                            }}
                            className={
                                'gap-0 [&>*]:shadow-[inset_0_1px_0_var(--hairline)]'
                            }
                        >
                            {shown.map(guest => (
                                <GuestRow
                                    key={guestKey(guest)}
                                    guest={guest}
                                    selected={guestKey(guest) === selected}
                                />
                            ))}
                            {shown.length === 0 && guests.length > 0 && (
                                <p className={'px-4 py-3'}>
                                    <Trans>No guests match "{query}".</Trans>
                                </p>
                            )}
                        </RadioGroup>
                    )}
                    {unreachable.map(({ nodeId, nodeName, reason }) => (
                        <div
                            key={nodeId}
                            className={
                                'flex min-h-13 items-center gap-3 py-2 pr-3 pl-4 shadow-[inset_0_1px_0_var(--hairline)]'
                            }
                        >
                            <NoticeDot />
                            <span
                                className={
                                    'flex min-w-0 flex-1 flex-wrap items-center gap-x-2.5'
                                }
                            >
                                <span className={'text-foreground font-medium'}>
                                    {nodeName}
                                </span>
                                <span
                                    className={
                                        'text-muted-foreground min-w-0 wrap-anywhere'
                                    }
                                >
                                    <Trans>Guests not listed · {reason}</Trans>
                                </span>
                            </span>
                            <Button
                                type={'button'}
                                size={'sm'}
                                variant={'outline'}
                                disabled={isRefetching}
                                onClick={() => refetch()}
                            >
                                <Trans>Retry</Trans>
                            </Button>
                        </div>
                    ))}
                    {containerCount > 0 && (
                        <p
                            className={
                                'text-hint text-muted-foreground px-4 py-3 shadow-[inset_0_1px_0_var(--hairline)]'
                            }
                        >
                            <Plural
                                value={containerCount}
                                one={
                                    "# container isn't listed. Convoy imports virtual machines only."
                                }
                                other={
                                    "# containers aren't listed. Convoy imports virtual machines only."
                                }
                            />
                        </p>
                    )}
                </CardContent>
            </Card>

            {picked && blockReason && (
                <NoticeLine>
                    <Trans>
                        <bdi>{pickedName}</bdi> can't be imported: {blockReason}
                        .
                    </Trans>
                </NoticeLine>
            )}
            {picked && previewError != null && (
                <Alert variant={'destructive'}>
                    <AlertTitle>
                        <Trans>
                            Couldn't read <bdi>{pickedName}</bdi>
                        </Trans>
                    </AlertTitle>
                    <AlertDescription>
                        <p>
                            {getApiErrorMessage(
                                previewError,
                                t`Try again. If the problem continues, check your connection.`
                            )}
                        </p>
                        <Button
                            type={'button'}
                            size={'sm'}
                            variant={'outline'}
                            className={'mt-2'}
                            onClick={onRetryPreview}
                        >
                            <Trans>Retry</Trans>
                        </Button>
                    </AlertDescription>
                </Alert>
            )}
        </>
    )
}

export default GuestStep
