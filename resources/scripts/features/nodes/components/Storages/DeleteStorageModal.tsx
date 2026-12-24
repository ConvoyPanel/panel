import useStoragesModalStore from '@/features/nodes/hooks/use-storages-modal-store.ts'
import {
    storageConsumersQuery,
    storageQueries,
} from '@/features/nodes/storages/api.ts'
import { deleteStorage } from '@/features/nodes/storages/api.ts'
import { NodeStorage } from '@/features/nodes/types.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Route as StorageRoute } from '@/routes/_app/admin/nodes.$nodeId/storages.tsx'
import { getApiErrorMessage } from '@/utils/http.ts'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import {
    ResponsiveDialog,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const DeleteStorageModal = () => {
    const { t } = useLingui()
    const { nodeId } = StorageRoute.useParams()
    const mutate = useQueryMutator<NodeStorage[]>(
        storageQueries.all(Number(nodeId))
    )
    const {
        open,
        data: storage,
        close,
    } = useModal(useStoragesModalStore, 'delete')

    const name = storage?.displayName ?? storage?.name

    const { data: consumers } = useQuery({
        ...storageConsumersQuery(storage?.id ?? 0),
        staleTime: 0,
    })
    // A storage other nodes have too only leaves this node, and keeps their servers' disks and
    // every backup.
    const isShared = !!storage?.sharedWith.length
    const servers = consumers?.servers.filter(
        server => !isShared || server.nodeId === Number(nodeId)
    ).length
    const backups = isShared ? 0 : consumers?.backups.length

    const [state, submit] = useAsyncFunction(
        async (currentStorage: NodeStorage) => {
            try {
                await deleteStorage(Number(nodeId), currentStorage.id)

                await mutate(data => {
                    if (!data) return data

                    return data.filter(item => item.id !== currentStorage.id)
                }, false)

                toast.add({ title: t`Storage deleted`, type: 'success' })
                close()
            } catch (e) {
                toast.add({
                    title: getApiErrorMessage(
                        e,
                        t`Couldn’t delete the storage.`
                    ),
                    type: 'error',
                })
                throw e
            }
        }
    )

    return (
        <ResponsiveDialog open={open} onOpenChange={open => !open && close()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>
                            Delete <bdi>{name}</bdi>?
                        </Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            Deleting this storage only removes it from Convoy.
                            The data on it stays on the node.
                        </Trans>
                        {!!backups && (
                            <>
                                {' '}
                                <Plural
                                    value={backups}
                                    one={
                                        'Its # backup is removed from Convoy too, and can no longer be restored from here.'
                                    }
                                    other={
                                        'Its # backups are removed from Convoy too, and can no longer be restored from here.'
                                    }
                                />
                            </>
                        )}
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                {!!servers && (
                    <Alert variant={'warning'}>
                        <AlertDescription>
                            <Plural
                                value={servers}
                                one={
                                    '# server has a disk on it. Move or delete the server first.'
                                }
                                other={
                                    '# servers have a disk on it. Move or delete them first.'
                                }
                            />
                        </AlertDescription>
                    </Alert>
                )}
                <ResponsiveDialogFooter>
                    <ResponsiveDialogClose
                        render={
                            <Button variant={'ghost'}>
                                <Trans>Cancel</Trans>
                            </Button>
                        }
                    />
                    <Button
                        autoFocus
                        loading={state.loading}
                        disabled={!!servers}
                        variant={'destructive'}
                        onClick={() => storage && submit(storage)}
                    >
                        <Trans>Delete storage</Trans>
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DeleteStorageModal
