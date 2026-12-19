import {
    provisionerQueries,
    useDeleteProvisionerMutation,
    useProvisioners,
} from '@/features/provisioners/api.ts'
import ProvisionerFormDialog, {
    type ProvisionerDialogTarget,
} from '@/features/provisioners/components/ProvisionerFormDialog.tsx'
import ProvisionerImagesDialog from '@/features/provisioners/components/ProvisionerImagesDialog.tsx'
import type { Provisioner } from '@/features/provisioners/types.ts'
import { isolate } from '@/utils/bidi.ts'
import { IconPlus } from '@tabler/icons-react'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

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
import PageToolbar from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const countOf = (count: number, noun: string) =>
    `${count} ${noun}${count === 1 ? '' : 's'}`

const Provisioners = () => {
    const {
        data: provisioners,
        isLoading,
        isError,
        refetch,
    } = useProvisioners()
    const [target, setTarget] = useState<ProvisionerDialogTarget | null>(null)
    const [imagesOf, setImagesOf] = useState<Provisioner | null>(null)
    const confirm = useConfirmationStore(state => state.confirm)
    const { mutate: remove } = useDeleteProvisionerMutation()

    const confirmAndDelete = async (provisioner: Provisioner) => {
        const confirmed = await confirm({
            title: `Delete ${isolate(provisioner.name)}?`,
            description:
                provisioner.imageCount > 0
                    ? `Deleting this provisioner removes it from ${countOf(provisioner.imageCount, 'image')}. Servers already being built still run it. This can’t be undone.`
                    : 'Deleting this provisioner removes its script and fields. This can’t be undone.',
            confirmText: 'Delete provisioner',
            confirmButton: { variant: 'destructive' },
        })

        if (!confirmed) return

        remove(provisioner.uuid, {
            onSuccess: async () => {
                toast.add({ title: 'Provisioner deleted', type: 'success' })
                await queryClient.invalidateQueries({
                    queryKey: provisionerQueries.all(),
                })
            },
            onError: () =>
                toast.add({
                    title: 'Couldn’t delete the provisioner.',
                    type: 'error',
                }),
        })
    }

    const edit = (provisioner: Provisioner) =>
        setTarget({ mode: 'edit', provisioner })

    const columns: CardTableColumn<Provisioner>[] = [
        {
            key: 'name',
            header: 'Name',
            cell: provisioner => (
                <button
                    type={'button'}
                    className={
                        'text-foreground block max-w-[16rem] truncate text-left font-medium underline-offset-4 hover:underline'
                    }
                    onClick={() => edit(provisioner)}
                >
                    <bdi>{provisioner.name}</bdi>
                </button>
            ),
        },
        {
            key: 'description',
            header: 'Description',
            fill: true,
            className: 'text-muted-foreground',
            cell: provisioner => (
                <span className={'block max-w-[28rem] truncate'}>
                    {provisioner.description}
                </span>
            ),
        },
        {
            key: 'fields',
            header: 'Fields',
            cell: provisioner =>
                provisioner.fields.length === 0 ? (
                    <span className={'text-muted-foreground'}>None</span>
                ) : (
                    <span className={'flex flex-wrap gap-1'}>
                        {provisioner.fields.map(field => (
                            <Tag key={field.key}>{field.key}</Tag>
                        ))}
                    </span>
                ),
        },
        {
            key: 'images',
            header: 'Images',
            align: 'right',
            className: 'tabular-nums',
            cell: provisioner => (
                <button
                    type={'button'}
                    // Underlined at rest, so the count reads as the way in
                    // to attaching it, not just a number.
                    className={
                        'text-foreground decoration-muted-foreground/50 hover:decoration-foreground underline underline-offset-4'
                    }
                    onClick={() => setImagesOf(provisioner)}
                    aria-label={`Images that run ${provisioner.name}`}
                >
                    {provisioner.imageCount}
                </button>
            ),
        },
        {
            key: 'actions',
            align: 'right',
            cell: provisioner => (
                <Actions>
                    <DropdownMenuItem onClick={() => edit(provisioner)}>
                        Edit
                    </DropdownMenuItem>
                    <DropdownMenuItem onClick={() => setImagesOf(provisioner)}>
                        Images
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => confirmAndDelete(provisioner)}
                    >
                        Delete
                    </DropdownMenuItem>
                </Actions>
            ),
        },
    ]

    const addButton = (
        <Button onClick={() => setTarget({ mode: 'new' })}>
            <IconPlus className={'size-4'} /> Add provisioner
        </Button>
    )

    const dialog = (
        <>
            <ProvisionerFormDialog
                target={target}
                close={() => setTarget(null)}
            />
            <ProvisionerImagesDialog
                provisioner={imagesOf}
                close={() => setImagesOf(null)}
            />
        </>
    )

    // None at all: the empty state is the page (Empty board).
    if (provisioners && provisioners.length === 0) {
        return (
            <>
                <SimpleEmptyState
                    page
                    illustration={'terminal'}
                    title={'No provisioners'}
                    description={'Add a script, then attach it to an image.'}
                    action={addButton}
                />
                {dialog}
            </>
        )
    }

    return (
        <>
            <Heading>Provisioners</Heading>
            <PageToolbar actions={addButton} />
            {isError && !provisioners ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : isLoading || !provisioners ? (
                <Skeleton className={'h-48 rounded-[12px]'} />
            ) : (
                <Card>
                    <CardTable
                        caption={'Provisioners'}
                        rows={provisioners}
                        rowKey={provisioner => provisioner.uuid}
                        columns={columns}
                    />
                </Card>
            )}
            {dialog}
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/provisioners')(
    {
        component: Provisioners,
    }
)
