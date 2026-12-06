import NewServerButton from '@/features/servers/components/admin/Create/NewServerButton'
import {
    serverPresetQueries,
    useServerPresets,
} from '@/features/servers/presets/api.ts'
import DeletePresetModal from '@/features/servers/presets/components/DeletePresetModal.tsx'
import EditPresetModal from '@/features/servers/presets/components/EditPresetModal.tsx'
import ShowPresetModal from '@/features/servers/presets/components/ShowPresetModal.tsx'
import { describePresetSettings } from '@/features/servers/presets/form-mapping.ts'
import createModalStore, { useOpenModal } from '@/hooks/create-modal-store.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import type { ServerPreset } from '@/types/server-preset'
import { createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { useState } from 'react'

import { Tag } from '@/components/ui/Badge'
import { DataTable } from '@/components/ui/DataTable'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import { Heading } from '@/components/ui/Typography'

export const useServerPresetsModalStore = createModalStore<
    ServerPreset,
    'show' | 'edit' | 'delete'
>()

const PresetName = ({ preset }: { preset: ServerPreset }) => {
    const openModal = useOpenModal(useServerPresetsModalStore)

    return (
        <button
            type='button'
            className='text-foreground block max-w-full truncate text-left font-medium underline-offset-4 hover:underline'
            onClick={() => openModal('show', preset)}
        >
            {preset.name}
        </button>
    )
}

// A preset that names a node also carries that node's storage and bridge, so
// it only applies cleanly there.
const PresetScope = ({ preset }: { preset: ServerPreset }) =>
    preset.settings.nodeId != null ? (
        <Tag>Node-specific</Tag>
    ) : (
        <span className='text-hint text-muted-foreground'>Any node</span>
    )

const PresetActions = ({ preset }: { preset: ServerPreset }) => {
    const openModal = useOpenModal(useServerPresetsModalStore)

    return (
        <>
            <DropdownMenuItem onClick={() => openModal('show', preset)}>
                View settings
            </DropdownMenuItem>
            <DropdownMenuItem onClick={() => openModal('edit', preset)}>
                Edit
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem
                variant='destructive'
                onClick={() => openModal('delete', preset)}
            >
                Delete
            </DropdownMenuItem>
        </>
    )
}

const columns: ColumnDef<ServerPreset>[] = [
    {
        header: 'Name',
        accessorKey: 'name',
        enableHiding: false,
        meta: { skeletonWidth: '8rem' },
        cell: ({ row }) => <PresetName preset={row.original} />,
    },
    {
        header: 'Description',
        accessorKey: 'description',
        meta: { skeletonWidth: '12rem' },
        cell: ({ row }) => (
            <span className='text-muted-foreground block max-w-[24rem] truncate'>
                {row.original.description}
            </span>
        ),
    },
    {
        header: 'Build',
        id: 'build',
        meta: { skeletonWidth: '12rem' },
        cell: ({ row }) => (
            <span className='text-muted-foreground whitespace-nowrap'>
                {describePresetSettings(row.original.settings)}
            </span>
        ),
    },
    {
        header: 'Scope',
        id: 'scope',
        meta: { skeletonWidth: '5rem' },
        cell: ({ row }) => <PresetScope preset={row.original} />,
    },
    actionsColumn<ServerPreset>(({ row }) => (
        <PresetActions preset={row.original} />
    )),
]

/**
 * Presets are written from the New server form, the only screen that knows
 * what a workable build looks like, so this page renames, shows and deletes
 * them rather than offering a second way to make one.
 */
const ServerPresetsIndex = () => {
    const { data, isError, refetch } = useServerPresets()
    const mutate = useQueryMutator<ServerPreset[]>(
        serverPresetQueries.list().queryKey
    )
    const [query, setQuery] = useState('')

    // Every preset comes in one request, so the search runs here.
    const needle = query.trim().toLowerCase()
    const filtered = data?.filter(preset =>
        preset.name.toLowerCase().includes(needle)
    )

    const overlays = (
        <>
            <ShowPresetModal />
            <EditPresetModal mutate={mutate} />
            <DeletePresetModal mutate={mutate} />
        </>
    )

    // None at all: the empty state is the page (Empty board).
    if (data && data.length === 0) {
        return (
            <>
                <SimpleEmptyState
                    page
                    illustration={'template'}
                    title='No presets'
                    description='Save a preset from the New server form.'
                    action={<NewServerButton />}
                />
                {overlays}
            </>
        )
    }

    return (
        <>
            <Heading>Server presets</Heading>
            <DataTable
                searchable
                searchPlaceholder='Search presets'
                toolbar
                query={query}
                setQuery={setQuery}
                data={filtered}
                columns={columns}
                skeletonRows={4}
                isError={isError}
                onRetry={refetch}
                mobileRow={row => {
                    const preset = row.original

                    return (
                        <div
                            role='listitem'
                            className='flex items-center gap-3 py-3 pr-2 pl-4'
                        >
                            <div className='flex min-w-0 flex-1 flex-col gap-1'>
                                <span className='flex min-w-0 items-center gap-1.5'>
                                    <PresetName preset={preset} />
                                    {preset.settings.nodeId != null && (
                                        <Tag>Node-specific</Tag>
                                    )}
                                </span>
                                <span className='text-hint text-muted-foreground truncate'>
                                    {describePresetSettings(preset.settings)}
                                </span>
                                {preset.description && (
                                    <span className='text-hint text-muted-foreground truncate'>
                                        {preset.description}
                                    </span>
                                )}
                            </div>
                            <Actions>
                                <PresetActions preset={preset} />
                            </Actions>
                        </div>
                    )
                }}
            />
            {overlays}
        </>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/server-presets'
)({
    component: ServerPresetsIndex,
})
