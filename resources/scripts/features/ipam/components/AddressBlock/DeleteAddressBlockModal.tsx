import { deleteAddressBlock } from '@/features/ipam/blocks/api.ts'
import blockCidr from '@/features/ipam/components/AddressBlock/blockCidr.ts'
import { useAddressBlockModal } from '@/features/ipam/hooks/use-address-block-modal.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import { PaginatedAddressBlocks } from '@/types/address-block.ts'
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
    addressBlockGroupId: number
    mutate: Mutator<PaginatedAddressBlocks>
}

const DeleteAddressBlockModal = ({ addressBlockGroupId, mutate }: Props) => {
    const { t } = useLingui()
    const {
        open,
        data: addressBlock,
        close,
    } = useModal(useAddressBlockModal, 'delete')

    const [state, submit] = useAsyncFunction(async () => {
        try {
            if (!addressBlock) return

            await deleteAddressBlock(addressBlockGroupId, addressBlock.id)

            await mutate(data => {
                if (!data) return

                return {
                    ...data,
                    items: data.items.filter(
                        item => item.id !== addressBlock.id
                    ),
                }
            }, false)

            toast.add({ title: t`Block deleted`, type: 'success' })
            close()
        } catch (e) {
            // A 403 carries the policy's reason, such as addresses still
            // assigned to servers.
            const message =
                e instanceof AxiosError && e.response?.status === 403
                    ? e.response.data.message
                    : undefined
            toast.add({
                title: message || t`Couldn't delete the block`,
                type: 'error',
            })
            throw e
        }
    })

    const cidr = addressBlock && blockCidr(addressBlock)

    return (
        <ResponsiveDialog open={open} onOpenChange={open => !open && close()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Delete {cidr}?</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            Deleting this block also deletes its addresses. This
                            can't be undone.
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

export default DeleteAddressBlockModal
