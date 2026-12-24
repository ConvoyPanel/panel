import {
    type ISO,
    deleteISO,
    isoQueries,
    updateISO,
    useISOs,
} from '@/features/isos/api'
import CreateISOModal from '@/features/isos/components/CreateISOModal'
import EditISOModal from '@/features/isos/components/EditISOModal'
import useUrlSort, { sortToken } from '@/hooks/use-url-sort.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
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
import LongText from '@/components/ui/Table/LongText.tsx'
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
    const { t } = useLingui()
    const [search, setSearch] = useState('')
    const { sorting, setSorting } = useUrlSort('sort', [
        'name',
        'fileName',
        'size',
    ])
    const { data, isLoading, isError, refetch } = useISOs(
        search || undefined,
        sortToken(sorting)
    )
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
        } catch (e) {
            toast.add({
                title: t`Couldn’t update the ISO.`,
                description: getApiErrorReason(e),
                type: 'error',
            })
        }
    }

    const confirmAndDelete = async (iso: ISO) => {
        const name = isolate(iso.name)
        const ok = await confirm({
            title: t`Delete ${name}?`,
            description: t`Deleting this ISO removes it from the library. A server that has it mounted keeps it until it’s ejected.`,
            confirmText: t`Delete ISO`,
            confirmButton: { variant: 'destructive' },
            action: () => deleteISO(iso.uuid),
            actionError: t`Couldn’t delete the ISO.`,
        })

        if (!ok) return

        toast.add({ title: t`ISO deleted`, type: 'success' })
        await refresh()
    }

    const columns: CardTableColumn<ISO>[] = [
        {
            key: 'name',
            sortable: true,
            header: t`Name`,
            cell: iso => (
                <span className={'flex min-w-0 items-center gap-1.5'}>
                    <span
                        className={
                            'text-foreground max-w-[16rem] truncate font-medium'
                        }
                    >
                        <LongText>{iso.name}</LongText>
                    </span>
                    {iso.isAdminOnly && (
                        <Tag>
                            <Trans>Admin only</Trans>
                        </Tag>
                    )}
                </span>
            ),
        },
        {
            key: 'fileName',
            sortable: true,
            header: t`File`,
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
            sortable: true,
            header: t`Size`,
            align: 'right',
            className: 'whitespace-nowrap tabular-nums',
            cell: iso =>
                iso.size ? (
                    formatSize(iso.size)
                ) : (
                    <span className={'text-muted-foreground'}>
                        <Trans>Unknown</Trans>
                    </span>
                ),
        },
        {
            key: 'source',
            header: t`Source`,
            className: 'text-muted-foreground',
            cell: iso => (iso.isHosted ? t`Hosted` : t`Linked`),
        },
        {
            key: 'actions',
            align: 'right',
            cell: iso => (
                <Actions>
                    <DropdownMenuItem onClick={() => setEditing(iso)}>
                        <Trans>Edit</Trans>
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        onClick={() => void setAdminOnly(iso, !iso.isAdminOnly)}
                    >
                        {iso.isAdminOnly
                            ? t`Show to customers`
                            : t`Hide from customers`}
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => void confirmAndDelete(iso)}
                    >
                        <Trans>Delete</Trans>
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
                title={t`No ISOs`}
                description={t`Add an ISO to mount on servers.`}
                action={<CreateISOModal />}
            />
        )
    }

    return (
        <>
            <Heading>
                <Trans>ISOs</Trans>
            </Heading>

            <PageToolbar actions={<CreateISOModal />}>
                <SearchInput
                    className={'w-full sm:w-[260px]'}
                    placeholder={t`Search ISOs`}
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
                        stackOnPhone
                        caption={t`ISOs`}
                        rows={isos}
                        rowKey={iso => iso.uuid}
                        columns={columns}
                        sorting={sorting}
                        setSorting={setSorting}
                        empty={
                            <SimpleEmptyState
                                illustration={'search'}
                                title={t`No matching ISOs`}
                                description={t`Change the search or clear it.`}
                                action={
                                    <Button
                                        variant={'outline'}
                                        onClick={() => setSearch('')}
                                    >
                                        <Trans>Clear search</Trans>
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
