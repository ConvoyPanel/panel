import Can from '@/features/auth/components/Can.tsx'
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
import useUrlSort from '@/hooks/use-url-sort.ts'
import { isolate } from '@/utils/bidi.ts'
import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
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
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import ListPage from '@/components/ui/ListPage'
import PageToolbar from '@/components/ui/PageToolbar'
import Actions from '@/components/ui/Table/Actions.tsx'
import LongText from '@/components/ui/Table/LongText.tsx'
import { toast } from '@/components/ui/Toast'

const Provisioners = () => {
    const { t } = useLingui()
    const { data: provisioners, isError, refetch } = useProvisioners()
    const [target, setTarget] = useState<ProvisionerDialogTarget | null>(null)
    const [imagesOf, setImagesOf] = useState<Provisioner | null>(null)
    const { sorting, setSorting } = useUrlSort()
    const confirm = useConfirmationStore(state => state.confirm)
    const { mutateAsync: remove } = useDeleteProvisionerMutation()

    const confirmAndDelete = async (provisioner: Provisioner) => {
        const name = isolate(provisioner.name)
        const count = provisioner.imageCount
        const confirmed = await confirm({
            title: t`Delete ${name}?`,
            description:
                count > 0
                    ? t`${plural(count, {
                          one: 'Deleting this provisioner removes it from # image. Servers already being built still run it. This can’t be undone.',
                          other: 'Deleting this provisioner removes it from # images. Servers already being built still run it. This can’t be undone.',
                      })}`
                    : t`Deleting this provisioner removes its script and fields. This can’t be undone.`,
            confirmText: t`Delete provisioner`,
            confirmButton: { variant: 'destructive' },
            action: () => remove(provisioner.uuid),
            actionError: t`Couldn’t delete the provisioner.`,
        })

        if (!confirmed) return

        toast.add({ title: t`Provisioner deleted`, type: 'success' })
        await queryClient.invalidateQueries({
            queryKey: provisionerQueries.all(),
        })
    }

    const edit = (provisioner: Provisioner) =>
        setTarget({ mode: 'edit', provisioner })

    const columns: CardTableColumn<Provisioner>[] = [
        {
            key: 'name',
            sortBy: provisioner => provisioner.name,
            header: t`Name`,
            cell: provisioner => (
                <Can
                    permission='image-groups.manage'
                    fallback={<LongText>{provisioner.name}</LongText>}
                >
                    <button
                        type={'button'}
                        className={
                            'text-foreground block max-w-[16rem] truncate text-left font-medium underline-offset-4 hover:underline'
                        }
                        onClick={() => edit(provisioner)}
                    >
                        <LongText>{provisioner.name}</LongText>
                    </button>
                </Can>
            ),
        },
        {
            key: 'description',
            header: t`Description`,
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
            phone: 'labeled',
            header: t`Fields`,
            cell: provisioner =>
                provisioner.fields.length === 0 ? (
                    <span className={'text-muted-foreground'}>
                        <Trans>None</Trans>
                    </span>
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
            phone: 'labeled',
            sortBy: provisioner => provisioner.imageCount,
            header: t`Images`,
            align: 'right',
            className: 'tabular-nums',
            cell: provisioner => {
                const name = isolate(provisioner.name)

                return (
                    <Can
                        permission='image-groups.manage'
                        fallback={provisioner.imageCount}
                    >
                        <button
                            type={'button'}
                            // Underlined at rest, so the count reads as the way in
                            // to attaching it, not just a number.
                            className={
                                'text-foreground decoration-muted-foreground/50 hover:decoration-foreground underline underline-offset-4'
                            }
                            onClick={() => setImagesOf(provisioner)}
                            aria-label={t`Images that run ${name}`}
                        >
                            {provisioner.imageCount}
                        </button>
                    </Can>
                )
            },
        },
        {
            key: 'actions',
            align: 'right',
            cell: provisioner => (
                <Actions permission='image-groups.manage'>
                    <DropdownMenuItem onClick={() => edit(provisioner)}>
                        <Trans>Edit</Trans>
                    </DropdownMenuItem>
                    <DropdownMenuItem onClick={() => setImagesOf(provisioner)}>
                        <Trans>Images</Trans>
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => confirmAndDelete(provisioner)}
                    >
                        <Trans>Delete</Trans>
                    </DropdownMenuItem>
                </Actions>
            ),
        },
    ]

    const addButton = (
        <Can permission='image-groups.manage'>
            <Button onClick={() => setTarget({ mode: 'new' })}>
                <IconPlus className={'size-4'} />
                <Trans>Add provisioner</Trans>
            </Button>
        </Can>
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

    return (
        <ListPage
            title={<Trans>Provisioners</Trans>}
            count={provisioners?.length}
            isLoading={!provisioners && !isError}
            empty={{
                illustration: 'terminal',
                title: t`No provisioners`,
                description: t`Add a script, then attach it to an image.`,
                action: addButton,
                permission: 'image-groups.manage',
            }}
            dialogs={dialog}
        >
            <PageToolbar actions={addButton} />
            {isError && !provisioners ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : (
                <Card>
                    <CardTable
                        stackOnPhone
                        caption={t`Provisioners`}
                        rows={provisioners}
                        rowKey={provisioner => provisioner.uuid}
                        columns={columns}
                        sorting={sorting}
                        setSorting={setSorting}
                    />
                </Card>
            )}
        </ListPage>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/provisioners')(
    {
        component: Provisioners,
    }
)
