import {
    type ISO,
    deleteISO,
    isoQueries,
    updateISO,
    useISOs,
} from '@/features/isos/api'
import CreateISOModal from '@/features/isos/components/CreateISOModal'
import EditISOModal from '@/features/isos/components/EditISOModal'
import { isolate } from '@/utils/bidi.ts'
import { useQueryClient } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import byteSize from 'byte-size'
import { useState } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Tag } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import { SearchInput } from '@/components/ui/Input'
import { PageToolbar } from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

export const Route = createLazyFileRoute('/_app/admin/_dashboard/isos')({
    component: IsoLibrary,
})

const formatSize = (bytes: number) => {
    const { value, unit } = byteSize(bytes, { units: 'iec', precision: 1 })

    return `${value} ${unit}`
}

function IsoLibrary() {
    const [search, setSearch] = useState('')
    const { data, isLoading, isError, refetch } = useISOs(search || undefined)
    const queryClient = useQueryClient()
    const confirm = useConfirmationStore(state => state.confirm)
    const [editing, setEditing] = useState<ISO | null>(null)

    const refresh = () =>
        queryClient.invalidateQueries({ queryKey: isoQueries.all() })

    const isos = data?.items ?? []

    const setAdminOnly = async (iso: ISO, isAdminOnly: boolean) => {
        try {
            await updateISO(iso.uuid, { name: iso.name, isAdminOnly })
            await refresh()
        } catch {
            toast.add({ title: 'Couldn’t update the ISO.', type: 'error' })
        }
    }

    const confirmAndDelete = async (iso: ISO) => {
        const ok = await confirm({
            title: `Delete ${isolate(iso.name)}?`,
            description:
                'Deleting this ISO removes it from the library. Nodes that already fetched it keep their copy.',
            confirmText: 'Delete ISO',
            confirmButton: { variant: 'destructive' },
        })

        if (!ok) return

        try {
            await deleteISO(iso.uuid)
            await refresh()
            toast.add({ title: 'ISO deleted', type: 'success' })
        } catch {
            toast.add({ title: 'Couldn’t delete the ISO.', type: 'error' })
        }
    }

    const columns: CardTableColumn<ISO>[] = [
        {
            key: 'name',
            header: 'Name',
            cell: iso => (
                <span className={'flex min-w-0 items-center gap-1.5'}>
                    <span
                        className={
                            'text-foreground max-w-[16rem] truncate font-medium'
                        }
                    >
                        <bdi>{iso.name}</bdi>
                    </span>
                    {iso.isAdminOnly && <Tag>Admin only</Tag>}
                </span>
            ),
        },
        {
            key: 'file',
            header: 'File',
            fill: true,
            className: 'text-muted-foreground',
            cell: iso => (
                <span className={'block max-w-[24rem] truncate'}>
                    {iso.fileName}
                </span>
            ),
        },
        {
            key: 'size',
            header: 'Size',
            align: 'right',
            className: 'tabular-nums',
            cell: iso =>
                iso.size ? (
                    formatSize(iso.size)
                ) : (
                    <span className={'text-muted-foreground'}>Unknown</span>
                ),
        },
        {
            key: 'source',
            header: 'Source',
            className: 'text-muted-foreground',
            cell: iso => (iso.isHosted ? 'Hosted' : 'Linked'),
        },
        {
            key: 'actions',
            align: 'right',
            cell: iso => (
                <Actions>
                    <DropdownMenuItem onClick={() => setEditing(iso)}>
                        Edit
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        onClick={() => void setAdminOnly(iso, !iso.isAdminOnly)}
                    >
                        {iso.isAdminOnly
                            ? 'Show to customers'
                            : 'Hide from customers'}
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => void confirmAndDelete(iso)}
                    >
                        Delete
                    </DropdownMenuItem>
                </Actions>
            ),
        },
    ]

    // None at all, and no search narrowing them: the empty state is the page
    // (Empty board).
    if (!search && data && isos.length === 0) {
        return (
            <SimpleEmptyState
                page
                illustration={'disc'}
                title={'No ISOs'}
                description={'Add an ISO to mount on servers.'}
                action={<CreateISOModal />}
            />
        )
    }

    return (
        <>
            <Heading>ISOs</Heading>

            <PageToolbar actions={<CreateISOModal />}>
                <SearchInput
                    className={'w-full sm:w-[260px]'}
                    placeholder={'Search ISOs'}
                    value={search}
                    onChange={event => setSearch(event.target.value)}
                />
            </PageToolbar>

            {isError && !data ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : isLoading ? (
                <Skeleton className={'h-48 rounded-[12px]'} />
            ) : (
                <Card>
                    <CardTable
                        caption={'ISOs'}
                        rows={isos}
                        rowKey={iso => iso.uuid}
                        columns={columns}
                        empty={
                            <SimpleEmptyState
                                illustration={'search'}
                                title={'No matching ISOs'}
                                description={'Change the search or clear it.'}
                                action={
                                    <Button
                                        variant={'outline'}
                                        onClick={() => setSearch('')}
                                    >
                                        Clear search
                                    </Button>
                                }
                            />
                        }
                    />
                </Card>
            )}

            <EditISOModal iso={editing} onClose={() => setEditing(null)} />
        </>
    )
}
