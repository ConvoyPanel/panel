import Can from '@/features/auth/components/Can.tsx'
import { useImageGroups } from '@/features/images/api.ts'
import CreateImageGroupModal from '@/features/images/components/CreateImageGroupModal.tsx'
import DeleteImageGroupModal from '@/features/images/components/DeleteImageGroupModal.tsx'
import EditImageGroupModal from '@/features/images/components/EditImageGroupModal.tsx'
import ImageGroupMark from '@/features/images/components/ImageGroupMark.tsx'
import ImageGroupSidebar from '@/features/images/components/ImageGroupSidebar.tsx'
import useImageGroupsModalStore from '@/features/images/hooks/use-image-groups-modal-store.ts'
import ImageCatalogSheet from '@/features/images/registry/ImageCatalogSheet.tsx'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import useUrlSort from '@/hooks/use-url-sort.ts'
import { ImageGroup } from '@/types/image.ts'
import { sortRows } from '@/utils/sort-rows.ts'
import { t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconLibrary, IconPlus } from '@tabler/icons-react'
import { createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { parseAsString, useQueryState } from 'nuqs'
import { useState } from 'react'

import { Tag } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import ListPage from '@/components/ui/ListPage'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import LongText from '@/components/ui/Table/LongText.tsx'

/**
 * The open group, in the address so it can be linked to. Opening one is a step in
 * the history: Back closes it.
 */
const useShownGroup = () =>
    useQueryState('group', parseAsString.withOptions({ history: 'push' }))

const ImageGroupName = ({ group }: { group: ImageGroup }) => {
    const [, show] = useShownGroup()

    return (
        <span className='flex min-w-0 items-center gap-2.5'>
            <ImageGroupMark icon={group.icon} />
            <button
                type='button'
                className='text-foreground truncate text-left font-medium underline-offset-4 hover:underline'
                onClick={() => void show(group.uuid)}
            >
                <LongText>{group.name}</LongText>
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
    const [, show] = useShownGroup()

    return (
        <>
            <DropdownMenuItem onClick={() => void show(group.uuid)}>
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
        enableSorting: true,
        header: ({ column }) => (
            <DataTableColumnHeader column={column} title={t`Name`} />
        ),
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
    actionsColumn<ImageGroup>(
        ({ row }) => <ImageGroupActions group={row.original} />,
        { permission: 'image-groups.manage' }
    ),
]

const ImagesIndex = () => {
    const { t } = useLingui()
    const { data: groups, isError, refetch } = useImageGroups({})
    const [browsing, setBrowsing] = useState(false)
    const [adding, setAdding] = useState(false)
    const [query, setQuery] = useState('')
    const { sorting, setSorting } = useUrlSort()
    const [shownUuid, setShownUuid] = useShownGroup()

    const browse = (
        <Button variant='outline' onClick={() => setBrowsing(true)}>
            <IconLibrary className='size-4' />
            <Trans>Browse catalog</Trans>
        </Button>
    )

    // The list is one request with every group in it, so the search
    // and the sort run here rather than as another round trip. Unsorted, the
    // groups are in the order set on them.
    const needle = query.trim().toLowerCase()
    const filtered = groups?.filter(group =>
        group.name.toLowerCase().includes(needle)
    )
    const [sort] = sorting
    const shown =
        filtered && sort
            ? sortRows(filtered, group => group.name, sort.desc)
            : filtered

    const addButton = (
        <Button onClick={() => setAdding(true)}>
            <IconPlus className={'size-4'} />
            <Trans>Add image group</Trans>
        </Button>
    )

    const overlays = (
        <>
            <CreateImageGroupModal open={adding} onOpenChange={setAdding} />
            <EditImageGroupModal />
            <DeleteImageGroupModal />
            <ImageGroupSidebar
                group={groups?.find(group => group.uuid === shownUuid) ?? null}
                close={() => void setShownUuid(null)}
            />
            <ImageCatalogSheet open={browsing} onOpenChange={setBrowsing} />
        </>
    )

    return (
        <ListPage
            title={<Trans>Images</Trans>}
            count={groups?.length}
            isLoading={!groups && !isError}
            empty={{
                illustration: 'disc',
                title: t`No images`,
                description: t`Import images from the catalog or add an image group.`,
                action: (
                    <>
                        {addButton}
                        {browse}
                    </>
                ),
                permission: 'image-groups.manage',
            }}
            dialogs={overlays}
        >
            <DataTable
                searchable
                searchPlaceholder={t`Search images`}
                toolbar
                query={query}
                setQuery={setQuery}
                sorting={sorting}
                setSorting={setSorting}
                data={shown}
                columns={columns}
                skeletonRows={6}
                isError={isError}
                onRetry={refetch}
                rightActions={
                    <Can permission='image-groups.manage'>
                        {browse}
                        {addButton}
                    </Can>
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
                            <Actions permission='image-groups.manage'>
                                <ImageGroupActions group={group} />
                            </Actions>
                        </div>
                    )
                }}
            />
        </ListPage>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/images')({
    component: ImagesIndex,
})

export default ImagesIndex
