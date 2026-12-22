import { deleteAddressBlockGroup } from '@/features/ipam/api.ts'
import useBlockGroupModalStore from '@/features/ipam/hooks/use-block-group-modal-store.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import { PaginatedAddressBlockGroups } from '@/types/address-block-group.ts'
import { Mutator } from '@/types/query.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { AxiosError } from 'axios'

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

interface Props {
    mutate: Mutator<PaginatedAddressBlockGroups>
}

const DeleteBlockGroupModal = ({ mutate }: Props) => {
    const { t } = useLingui()
    const {
        open,
        data: blockGroup,
        close,
    } = useModal(useBlockGroupModalStore, 'delete')

    const [state, submit] = useAsyncFunction(async () => {
        try {
            if (!blockGroup) return

            await deleteAddressBlockGroup(blockGroup.id)

            await mutate(data => {
                if (!data) return

                return {
                    ...data,
                    items: data.items.filter(item => item.id !== blockGroup.id),
                }
            }, false)

            toast.add({ title: t`Block group deleted`, type: 'success' })
            close()
        } catch (e) {
            // A 403 carries the policy's reason, such as addresses still
            // assigned to servers.
            const message =
                e instanceof AxiosError && e.response?.status === 403
                    ? e.response.data.message
                    : undefined
            toast.add({
                title: message || t`Couldn't delete the block group`,
                type: 'error',
            })

            throw e
        }
    })

    const name = blockGroup?.name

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
                            Deleting this block group also deletes its blocks
                            and their addresses. This can't be undone.
                        </Trans>
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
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
                        variant={'destructive'}
                        onClick={submit}
                    >
                        <Trans>Delete</Trans>
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DeleteBlockGroupModal
