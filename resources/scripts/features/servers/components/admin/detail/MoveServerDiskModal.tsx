import StoragePicker from '@/features/servers/components/admin/Create/pickers/StoragePicker'
import {
    type ServerDisk,
    useMoveServerDisk,
} from '@/features/servers/disks/api.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage, handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { useLingui } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { Form, FormButton } from '@/components/ui/Form'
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

const schema = z.object({
    storageId: z.string({ error: 'Pick a storage.' }).min(1, 'Pick a storage.'),
})

interface Props {
    serverId: number
    nodeId: number | null
    disk: ServerDisk | null
    onOpenChange: (open: boolean) => void
}

/** Moves a disk to another storage on the server's node. */
const MoveServerDiskModal = ({
    serverId,
    nodeId,
    disk,
    onOpenChange,
}: Props) => {
    const { t } = useLingui()
    const move = useMoveServerDisk(serverId)
    const form = useForm({
        resolver: zodResolver(schema),
        defaultValues: { storageId: '' },
    })

    useEffect(() => {
        if (disk) form.reset({ storageId: '' })
    }, [disk, form])

    const submit = async ({ storageId }: z.infer<typeof schema>) => {
        if (!disk) return

        try {
            const moved = await move.mutateAsync({
                diskId: disk.id,
                storageId: Number(storageId),
            })
            onOpenChange(false)
            toast.add({
                title: moved.movingToStorageName
                    ? `Moving to ${isolate(moved.movingToStorageName)}`
                    : 'Disk moved',
                description: moved.movingToStorageName
                    ? 'The disk stays usable while it copies.'
                    : undefined,
                type: 'success',
            })
        } catch (e) {
            if (
                !handleFormErrors(e, form.setError, { storage_id: 'storageId' })
            ) {
                toast.add({
                    title: t`Couldn’t move the disk`,
                    description: getApiErrorMessage(e, '') || undefined,
                    type: 'error',
                })
            }
        }
    }

    return (
        <ResponsiveDialog open={!!disk} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        Move {disk?.interface ?? 'disk'}
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        Proxmox copies the disk while the server runs, then
                        removes it from {disk?.storageName ?? 'its storage'}.
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody>
                            <StoragePicker
                                nodeId={nodeId}
                                requiredContentTypes={['storesKvm']}
                            />
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        Cancel
                                    </Button>
                                }
                            />
                            <FormButton>Move</FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default MoveServerDiskModal
