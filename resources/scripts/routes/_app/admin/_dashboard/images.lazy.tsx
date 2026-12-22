import { useImageGroups } from '@/features/images/api.ts'
import CreateImageGroupModal from '@/features/images/components/CreateImageGroupModal.tsx'
import DeleteImageGroupModal from '@/features/images/components/DeleteImageGroupModal.tsx'
import EditImageGroupModal from '@/features/images/components/EditImageGroupModal.tsx'
import ImageGroupMark from '@/features/images/components/ImageGroupMark.tsx'
import ImageGroupSidebar from '@/features/images/components/ImageGroupSidebar.tsx'
import useImageGroupsModalStore from '@/features/images/hooks/use-image-groups-modal-store.ts'
import ImageCatalogSheet from '@/features/images/registry/ImageCatalogSheet.tsx'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import { ImageGroup } from '@/types/image.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconLibrary } from '@tabler/icons-react'
import { createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { useState } from 'react'

import { Tag } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import { Heading } from '@/components/ui/Typography'

const ImageGroupName = ({ group }: { group: ImageGroup }) => {
    const openModal = useOpenModal(useImageGroupsModalStore)

    return (
        <span className='flex min-w-0 items-center gap-2.5'>
            <ImageGroupMark icon={group.icon} />
            <button
                type='button'
                className='text-foreground truncate text-left font-medium underline-offset-4 hover:underline'
                onClick={() => openModal('show', group)}
            >
                <bdi>{group.name}</bdi>
            </button>
            {group.isAdminOnly && (
                <Tag>
                    <Trans>Admin only</Trans>
                </Tag>
            )}
        </span>
    )
}

const ImageGroupActions = ({ group }: { group: ImageGroup }) => {
    const openModal = useOpenModal(useImageGroupsModalStore)

    return (
        <>
            <DropdownMenuItem onClick={() => openModal('show', group)}>
                <Trans>View images</Trans>
            </DropdownMenuItem>
            <DropdownMenuItem onClick={() => openModal('edit', group)}>
                <Trans>Edit</Trans>
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem
                variant='destructive'
                onClick={() => openModal('delete', group)}
            >
                <Trans>Delete</Trans>
            </DropdownMenuItem>
        </>
    )
}

const columns: ColumnDef<ImageGroup>[] = [
    {
        header: () => <Trans>Name</Trans>,
        accessorKey: 'name',
        enableHiding: false,
        meta: { skeletonWidth: '8rem' },
        cell: ({ row }) => <ImageGroupName group={row.original} />,
    },
    {
        header: () => <Trans>Description</Trans>,
        accessorKey: 'description',
        meta: { skeletonWidth: '14rem' },
        cell: ({ row }) => (
            <span className='text-muted-foreground block max-w-[36rem] truncate'>
                {row.original.description}
            </span>
        ),
    },
    actionsColumn<ImageGroup>(({ row }) => (
        <ImageGroupActions group={row.original} />
    )),
]

const ImagesIndex = () => {
    const { t } = useLingui()
    const { data: groups, isError, refetch } = useImageGroups({})
    const [browsing, setBrowsing] = useState(false)
    const [query, setQuery] = useState('')

    const browse = (
        <Button variant='outline' onClick={() => setBrowsing(true)}>
            <IconLibrary className='size-4' />
            <Trans>Browse catalogue</Trans>
        </Button>
    )

    // The list is one request with every group in it, so the search runs
    // here rather than as another round trip.
    const needle = query.trim().toLowerCase()
    const filtered = groups?.filter(group =>
        group.name.toLowerCase().includes(needle)
    )

    const overlays = (
        <>
            <EditImageGroupModal />
            <DeleteImageGroupModal />
            <ImageGroupSidebar />
            <ImageCatalogSheet open={browsing} onOpenChange={setBrowsing} />
        </>
    )

    // No groups at all: the empty state is the page (Empty board).
    if (groups && groups.length === 0) {
        return (
            <>
                <SimpleEmptyState
                    page
                    illustration={'disc'}
                    title={t`No images`}
                    description={t`Import images from the catalogue or add an image group.`}
                    action={
                        <>
                            <CreateImageGroupModal />
                            {browse}
                        </>
                    }
                />
                {overlays}
            </>
        )
    }

    return (
        <>
            <Heading>
                <Trans>Images</Trans>
            </Heading>
            <DataTable
                searchable
                searchPlaceholder={t`Search images`}
                toolbar
                query={query}
                setQuery={setQuery}
                data={filtered}
                columns={columns}
                skeletonRows={6}
                isError={isError}
                onRetry={refetch}
                rightActions={
                    <>
                        {browse}
                        <CreateImageGroupModal />
                    </>
                }
                mobileRow={row => {
                    const group = row.original

                    return (
                        <div
                            role='listitem'
                            className='flex items-center gap-3 py-3 pr-2 pl-4'
                        >
                            <div className='flex min-w-0 flex-1 flex-col gap-1'>
                                <ImageGroupName group={group} />
                                {group.description && (
                                    <span className='text-hint text-muted-foreground truncate pl-[34px]'>
                                        {group.description}
                                    </span>
                                )}
                            </div>
                            <Actions>
                                <ImageGroupActions group={group} />
                            </Actions>
                        </div>
                    )
                }}
            />
            {overlays}
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/images')({
    component: ImagesIndex,
})

export default ImagesIndex
