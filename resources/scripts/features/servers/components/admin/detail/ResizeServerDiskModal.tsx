import {
    type ServerDisk,
    useResizeServerDisk,
} from '@/features/servers/disks/api.ts'
import { getApiErrorMessage, handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import byteSize from 'byte-size'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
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

const BYTES_PER_GIB = 1024 * 1024 * 1024

const resizeDiskSchema = z.object({
    // GiB — grow only. The exact "larger than current" check is enforced by the
    // backend (`cannot_shrink_disk`); here we just require a positive integer.
    size: z.coerce.number().int().min(1),
})

type ResizeDiskSchema = z.infer<typeof resizeDiskSchema>

interface Props {
    serverId: number
    disk: ServerDisk | null
    onOpenChange: (open: boolean) => void
}

const ResizeServerDiskModal = ({ serverId, disk, onOpenChange }: Props) => {
    const { t } = useLingui()
    const resize = useResizeServerDisk(serverId)

    const diskName = disk?.interface
    const diskSize = byteSize(disk?.size ?? 0, { units: 'iec' }).toString()
    const currentGib = disk ? Math.ceil(disk.size / BYTES_PER_GIB) : 0

    const form = useForm<z.input<typeof resizeDiskSchema>>({
        resolver: zodResolver(resizeDiskSchema),
        defaultValues: { size: currentGib },
    })

    useEffect(() => {
        if (disk) form.reset({ size: Math.ceil(disk.size / BYTES_PER_GIB) })
    }, [disk])

    const submit = async (data: ResizeDiskSchema) => {
        if (!disk) return

        try {
            await resize.mutateAsync({
                diskId: disk.id,
                size: data.size * BYTES_PER_GIB,
            })
            toast.add({ title: t`Disk resized`, type: 'success' })
            onOpenChange(false)
        } catch (e) {
            const handled = handleFormErrors(e, form.setError, { size: 'size' })
            if (!handled)
                toast.add({
                    title: t`Couldn’t resize the disk`,
                    description: getApiErrorMessage(e, '') || undefined,
                    type: 'error',
                })
        }
    }

    return (
        <ResponsiveDialog open={disk !== null} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Resize disk</Trans>
                    </ResponsiveDialogTitle>
                    {disk && (
                        <ResponsiveDialogDescription>
                            {diskName ? (
                                <Trans>
                                    {diskName} is currently {diskSize}. Disks
                                    can only grow.
                                </Trans>
                            ) : (
                                <Trans>
                                    This disk is currently {diskSize}. Disks can
                                    only grow.
                                </Trans>
                            )}
                        </ResponsiveDialogDescription>
                    )}
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit as never)}>
                        <ResponsiveDialogBody>
                            <InputForm
                                name={'size'}
                                label={t`New size (GiB)`}
                                type={'number'}
                                min={currentGib}
                            />
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton>
                                <Trans>Resize</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default ResizeServerDiskModal
