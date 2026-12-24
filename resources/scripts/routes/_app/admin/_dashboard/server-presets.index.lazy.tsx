import Can from '@/features/auth/components/Can.tsx'
import PageLink from '@/features/auth/components/PageLink.tsx'
import { useImageCatalog } from '@/features/images/use-image-catalog.ts'
import {
    serverPresetQueries,
    useServerPresets,
} from '@/features/servers/presets/api.ts'
import DeletePresetModal from '@/features/servers/presets/components/DeletePresetModal.tsx'
import {
    describePresetPlacement,
    describePresetSettings,
} from '@/features/servers/presets/form-mapping.ts'
import createModalStore, { useOpenModal } from '@/hooks/create-modal-store.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import type { ServerPreset } from '@/types/server-preset'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { Link, createLazyFileRoute, useNavigate } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { useState } from 'react'

import { Tag } from '@/components/ui/Badge'
import { buttonVariants } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import ListPage from '@/components/ui/ListPage'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import LongText from '@/components/ui/Table/LongText.tsx'

export const useServerPresetsModalStore = createModalStore<
    ServerPreset,
    'delete'
>()

const PresetName = ({ preset }: { preset: ServerPreset }) => (
    <PageLink
        to={'/admin/server-presets/$presetUuid'}
        params={{ presetUuid: preset.uuid }}
        className='text-foreground block max-w-full truncate text-left font-medium underline-offset-4 hover:underline'
    >
        <LongText>{preset.name}</LongText>
    </PageLink>
)

// A preset that names a node also carries that node's storage and bridge, so
// it only applies cleanly there.
const PresetScope = ({ preset }: { preset: ServerPreset }) =>
    preset.settings.nodeId != null ? (
        <Tag>
            <Trans>Node-specific</Trans>
        </Tag>
    ) : (
        <span className='text-hint text-muted-foreground'>
            {describePresetPlacement(preset.settings)}
        </span>
    )

/** A preset outlives its image, and is then without an operating system. */
const DeletedImage = ({ preset }: { preset: ServerPreset }) =>
    useImageCatalog().isDeleted(preset.settings.imageUuid) && (
        <span className='text-danger-text'>
            {' · '}
            <Trans>Image deleted</Trans>
        </span>
    )

const PresetActions = ({ preset }: { preset: ServerPreset }) => {
    const openModal = useOpenModal(useServerPresetsModalStore)
    const navigate = useNavigate()

    return (
        <>
            <DropdownMenuItem
                onClick={() =>
                    navigate({
                        to: '/admin/server-presets/$presetUuid',
                        params: { presetUuid: preset.uuid },
                    })
                }
            >
                <Trans>Edit</Trans>
            </DropdownMenuItem>
            <DropdownMenuItem
                onClick={() =>
                    navigate({
                        to: '/admin/server-presets/create',
                        search: { from: preset.uuid },
                    })
                }
            >
                <Trans>Duplicate</Trans>
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem
                variant='destructive'
                onClick={() => openModal('delete', preset)}
            >
                <Trans>Delete</Trans>
            </DropdownMenuItem>
        </>
    )
}

const columns: ColumnDef<ServerPreset>[] = [
    {
        header: () => <Trans>Name</Trans>,
        accessorKey: 'name',
        enableHiding: false,
        meta: { skeletonWidth: '8rem' },
        cell: ({ row }) => <PresetName preset={row.original} />,
    },
    {
        header: () => <Trans>Description</Trans>,
        accessorKey: 'description',
        meta: { skeletonWidth: '12rem' },
        cell: ({ row }) => (
            <span className='text-muted-foreground block max-w-[24rem] truncate'>
                {row.original.description}
            </span>
        ),
    },
    {
        header: () => <Trans context={'CPU, memory and disk'}>Build</Trans>,
        id: 'build',
        meta: { skeletonWidth: '12rem' },
        cell: ({ row }) => (
            <span className='text-muted-foreground whitespace-nowrap'>
                {describePresetSettings(row.original.settings)}
                <DeletedImage preset={row.original} />
            </span>
        ),
    },
    {
        header: () => <Trans>Scope</Trans>,
        id: 'scope',
        meta: { skeletonWidth: '5rem' },
        cell: ({ row }) => <PresetScope preset={row.original} />,
    },
    actionsColumn<ServerPreset>(
        ({ row }) => <PresetActions preset={row.original} />,
        { permission: 'servers.manage' }
    ),
]

const NewPresetButton = () => (
    <Can permission='servers.manage'>
        <Link
            to={'/admin/server-presets/create'}
            className={buttonVariants({ variant: 'default' })}
        >
            <IconPlus className={'size-4'} />
            <Trans>New preset</Trans>
        </Link>
    </Can>
)

/**
 * Presets are made here or saved from the New server form, and edited here
 * in full.
 */
const ServerPresetsIndex = () => {
    const { t } = useLingui()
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

    const overlays = <DeletePresetModal mutate={mutate} />

    return (
        <ListPage
            title={<Trans>Server presets</Trans>}
            count={data?.length}
            isLoading={!data && !isError}
            empty={{
                illustration: 'template',
                title: t`No presets`,
                description: t`Create a preset, or save one from the New server form.`,
                action: <NewPresetButton />,
                permission: 'servers.manage',
            }}
            dialogs={overlays}
        >
            <DataTable
                searchable
                searchPlaceholder={t`Search presets`}
                toolbar
                query={query}
                setQuery={setQuery}
                data={filtered}
                columns={columns}
                skeletonRows={4}
                isError={isError}
                onRetry={refetch}
                rightActions={<NewPresetButton />}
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
                                        <Tag>
                                            <Trans>Node-specific</Trans>
                                        </Tag>
                                    )}
                                </span>
                                <span className='text-hint text-muted-foreground truncate'>
                                    {describePresetSettings(preset.settings)}
                                    <DeletedImage preset={preset} />
                                </span>
                                {preset.description && (
                                    <span className='text-hint text-muted-foreground truncate'>
                                        {preset.description}
                                    </span>
                                )}
                            </div>
                            <Actions permission='servers.manage'>
                                <PresetActions preset={preset} />
                            </Actions>
                        </div>
                    )
                }}
            />
        </ListPage>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/server-presets/'
)({
    component: ServerPresetsIndex,
})
