import useAdminPermission from '@/features/auth/use-admin-permission.ts'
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
import { plural } from '@lingui/core/macro'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { type FormEvent, useEffect, useState } from 'react'

import { Button } from '@/components/ui/Button'
import { Input } from '@/components/ui/Input'
import { technicalInput } from '@/components/ui/Input/technical.ts'
import { Label } from '@/components/ui/Label'
import { NoticeLine } from '@/components/ui/Notice'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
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
    const backups = isShared ? 0 : (consumers?.restorableBackups ?? 0)
    const backupServers = consumers?.restorableBackupServers ?? 0

    // Which is what deleting them with the storage does.
    const canDeleteBackups = useAdminPermission('servers.manage')
    const [typedName, setTypedName] = useState('')

    useEffect(() => {
        if (open) setTypedName('')
    }, [open])

    const hasToConfirm = backups > 0 && !servers
    const canDelete =
        !!consumers &&
        !servers &&
        (!hasToConfirm || (canDeleteBackups && typedName.trim() === name))

    const [state, submit] = useAsyncFunction(
        async (currentStorage: NodeStorage) => {
            try {
                await deleteStorage(Number(nodeId), currentStorage.id, {
                    deleteBackups: backups > 0,
                })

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

    const confirm = (event: FormEvent) => {
        event.preventDefault()

        if (storage && canDelete && !state.loading) submit(storage)
    }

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
                        {hasToConfirm ? (
                            plural(backups, {
                                one: "# backup is on this storage. It disappears from Convoy and can't be restored from here again. The file stays on the storage.",
                                other: `# backups of ${plural(backupServers, {
                                    one: '# server',
                                    other: '# servers',
                                })} are on this storage. They disappear from Convoy and can't be restored from here again. The files stay on the storage.`,
                            })
                        ) : (
                            <Trans>
                                Deleting this storage only removes it from
                                Convoy. The data on it stays on the node.
                            </Trans>
                        )}
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>

                <form noValidate onSubmit={confirm} className={'contents'}>
                    {(!!servers || hasToConfirm) && (
                        <ResponsiveDialogBody>
                            {servers ? (
                                <NoticeLine>
                                    <Plural
                                        value={servers}
                                        one={
                                            '# server has a disk on it. Move or delete the server first.'
                                        }
                                        other={
                                            '# servers have a disk on it. Move or delete them first.'
                                        }
                                    />
                                </NoticeLine>
                            ) : !canDeleteBackups ? (
                                <NoticeLine>
                                    <Trans>
                                        Your role can't delete backups, so it
                                        can't delete this storage.
                                    </Trans>
                                </NoticeLine>
                            ) : (
                                <div className={'flex flex-col gap-2'}>
                                    <Label htmlFor={'confirm-storage-name'}>
                                        {/* One span: the label is a flex row. */}
                                        <span>
                                            <Trans>
                                                Type{' '}
                                                <b className={'font-medium'}>
                                                    <bdi>{name}</bdi>
                                                </b>{' '}
                                                to confirm
                                            </Trans>
                                        </span>
                                    </Label>
                                    <Input
                                        id={'confirm-storage-name'}
                                        autoComplete={'off'}
                                        {...technicalInput}
                                        value={typedName}
                                        onChange={event =>
                                            setTypedName(event.target.value)
                                        }
                                    />
                                </div>
                            )}
                        </ResponsiveDialogBody>
                    )}
                    <ResponsiveDialogFooter>
                        <ResponsiveDialogClose
                            render={
                                <Button variant={'ghost'} type={'button'}>
                                    <Trans>Cancel</Trans>
                                </Button>
                            }
                        />
                        <Button
                            type={'submit'}
                            loading={state.loading}
                            disabled={!canDelete}
                            variant={'destructive'}
                        >
                            <Trans>Delete storage</Trans>
                        </Button>
                    </ResponsiveDialogFooter>
                </form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DeleteStorageModal
