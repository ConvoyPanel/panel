import {
    type AdoptableGuest,
    useAdoptableGuests,
} from '@/features/adoption/api.ts'
import AdoptGuestModal from '@/features/adoption/components/AdoptGuestModal.tsx'
import { createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import byteSize from 'byte-size'
import { useState } from 'react'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { StatusDot, type StatusTone } from '@/components/ui/Status'
import { Heading } from '@/components/ui/Typography'

const formatBytes = (bytes: number) => {
    const size = byteSize(bytes, { units: 'iec', precision: 1 })

    return `${size.value} ${size.unit}`
}

const guestName = (guest: AdoptableGuest) => guest.name ?? `VMID ${guest.vmid}`

const resources = (guest: AdoptableGuest) =>
    [
        `${guest.cpuCount} vCPU`,
        formatBytes(guest.memory),
        formatBytes(guest.diskSize),
    ].join(' · ')

/** Proxmox's `status` (running, stopped, paused) as a dot and a word. */
const powerTone = (status: string): StatusTone =>
    status === 'running'
        ? 'success'
        : status === 'stopped'
          ? 'neutral'
          : 'warning'

const GuestState = ({ status }: { status: string }) => (
    <StatusDot tone={powerTone(status)} className={'capitalize'}>
        {status}
    </StatusDot>
)

const matches = (guest: AdoptableGuest, query: string) => {
    const needle = query.trim().toLowerCase()

    if (!needle) return true

    return [guest.name ?? '', guest.nodeName, String(guest.vmid)].some(value =>
        value.toLowerCase().includes(needle)
    )
}

const AdoptableGuestsIndex = () => {
    const { data, isPending, isError, refetch } = useAdoptableGuests()
    const [adopting, setAdopting] = useState<AdoptableGuest | null>(null)
    const [query, setQuery] = useState('')

    /*
     * The row's one action, or why it has none. A disabled button with the
     * reason hidden in a tooltip reads as a broken feature, so the reason
     * takes the button's place.
     */
    const adoptAction = (guest: AdoptableGuest) =>
        guest.blockedReason ? (
            <span className={'text-hint text-muted-foreground'}>
                {guest.blockedReason}
            </span>
        ) : (
            <Button
                size={'sm'}
                variant={'outline'}
                onClick={() => setAdopting(guest)}
            >
                Adopt
            </Button>
        )

    const columns: ColumnDef<AdoptableGuest>[] = [
        {
            header: 'Name',
            accessorKey: 'name',
            enableHiding: false,
            meta: { skeletonWidth: '8rem' },
            cell: ({ row }) => (
                <span className={'text-foreground font-medium'}>
                    {guestName(row.original)}
                </span>
            ),
        },
        {
            header: 'Node',
            accessorKey: 'nodeName',
            meta: { skeletonWidth: '5rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground'}>
                    {row.original.nodeName}
                </span>
            ),
        },
        {
            header: 'VMID',
            accessorKey: 'vmid',
            meta: { skeletonWidth: '3rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground tabular-nums'}>
                    {row.original.vmid}
                </span>
            ),
        },
        {
            header: 'Power',
            accessorKey: 'status',
            size: 120,
            meta: { skeletonWidth: '4rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground'}>
                    <GuestState status={row.original.status} />
                </span>
            ),
        },
        {
            header: 'Resources',
            id: 'resources',
            meta: { skeletonWidth: '9rem' },
            cell: ({ row }) => (
                <span
                    className={
                        'text-muted-foreground whitespace-nowrap tabular-nums'
                    }
                >
                    {resources(row.original)}
                </span>
            ),
        },
        {
            id: 'actions',
            header: '',
            enableHiding: false,
            meta: { align: 'right' },
            cell: ({ row }) => adoptAction(row.original),
        },
    ]

    const guests = data?.guests ?? []
    const unreachable = data?.unreachable ?? []

    // Nothing to adopt and every node answered: the empty state is the page.
    // With a node that didn't answer, the list stays up to say so.
    if (data && guests.length === 0 && unreachable.length === 0) {
        return (
            <SimpleEmptyState
                page
                illustration={'server'}
                title={'No unmanaged guests'}
            />
        )
    }

    /*
     * One notice for every node that couldn't be asked, inside the list it
     * leaves incomplete rather than a banner per node over the page.
     */
    const notice =
        unreachable.length > 0 ? (
            <Alert variant={'destructive'}>
                <AlertTitle>
                    {unreachable.length === 1
                        ? `Couldn’t list the guests on ${unreachable[0].nodeName}`
                        : `Couldn’t list the guests on ${unreachable.length} nodes`}
                </AlertTitle>
                <AlertDescription>
                    {unreachable.map(scope => (
                        <p key={scope.nodeId}>
                            {unreachable.length > 1 && `${scope.nodeName}: `}
                            {scope.reason}
                        </p>
                    ))}
                </AlertDescription>
            </Alert>
        ) : undefined

    return (
        <>
            <Heading>Unmanaged guests</Heading>

            <DataTable
                data={
                    isPending
                        ? undefined
                        : guests.filter(guest => matches(guest, query))
                }
                columns={columns}
                searchable
                searchPlaceholder={'Search guests'}
                query={query}
                setQuery={setQuery}
                toolbar
                notice={notice}
                isError={isError}
                onRetry={refetch}
                mobileRow={row => {
                    const guest = row.original

                    return (
                        <div
                            role={'listitem'}
                            className={'flex items-center gap-3 py-3 pr-2 pl-4'}
                        >
                            <div className={'flex min-w-0 flex-1 flex-col gap-1'}>
                                <span
                                    className={
                                        'text-foreground truncate font-medium'
                                    }
                                >
                                    {guestName(guest)}
                                </span>
                                <span
                                    className={
                                        'text-hint text-muted-foreground truncate'
                                    }
                                >
                                    {guest.nodeName} · VMID {guest.vmid}
                                </span>
                                <span
                                    className={
                                        'text-hint text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1'
                                    }
                                >
                                    <GuestState status={guest.status} />
                                    <span className={'tabular-nums'}>
                                        {resources(guest)}
                                    </span>
                                </span>
                            </div>
                            <div className={'shrink-0 pr-2'}>
                                {adoptAction(guest)}
                            </div>
                        </div>
                    )
                }}
            />

            <AdoptGuestModal
                guest={adopting}
                onClose={() => setAdopting(null)}
            />
        </>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/adoptable-guests'
)({
    component: AdoptableGuestsIndex,
})
