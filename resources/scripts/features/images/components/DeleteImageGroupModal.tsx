import { deleteImageGroup, imageGroupQueries } from '@/features/images/api.ts'
import useImageGroupsModalStore from '@/features/images/hooks/use-image-groups-modal-store.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { ImageGroup } from '@/types/image.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'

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

const DeleteImageGroupModal = () => {
    const { t } = useLingui()
    const mutate = useQueryMutator<ImageGroup[]>(
        imageGroupQueries.list({}).queryKey
    )
    const {
        open: isOpen,
        data: modalData,
        close,
    } = useModal(useImageGroupsModalStore, 'delete')

    const { mutate: trigger, isPending: isMutating } = useMutation({
        mutationFn: (uuid: string) => deleteImageGroup(uuid),
        onSuccess: () => {
            mutate(currentData => {
                if (!currentData || !modalData) return currentData
                return currentData.filter(
                    group => group.uuid !== modalData.uuid
                )
            }, false)
            close()
            toast.add({
                title: t`Image group deleted`,
                type: 'success',
            })
        },
        onError: () => {
            toast.add({
                title: t`Couldn’t delete the image group.`,
                type: 'error',
            })
        },
    })

    const submit = () => {
        if (!modalData) return
        trigger(modalData.uuid)
    }

    const name = modalData?.name

    return (
        <ResponsiveDialog open={isOpen} onOpenChange={() => close()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>
                            Delete <bdi>{name}</bdi>?
                        </Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            Deleting this image group also deletes its images
                            and their versions. Servers already built from them
                            keep running. This can’t be undone.
                        </Trans>
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogFooter className={'mt-4'}>
                    <ResponsiveDialogClose
                        render={
                            <Button
                                variant={'ghost'}
                                type={'button'}
                                disabled={isMutating}
                            >
                                <Trans>Cancel</Trans>
                            </Button>
                        }
                    />
                    <Button
                        onClick={submit}
                        loading={isMutating}
                        variant={'destructive'}
                    >
                        <Trans>Delete image group</Trans>
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DeleteImageGroupModal
