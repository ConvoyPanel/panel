import { deleteAddress } from '@/features/ipam/blocks/addresses/api.ts'
import { useAddressModal } from '@/features/ipam/hooks/use-address-modal.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import { PaginatedAddresses } from '@/types/address.ts'
import { Mutator } from '@/types/query.ts'
import { useMutation } from '@tanstack/react-query'
import { useParams } from '@tanstack/react-router'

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
    mutate: Mutator<PaginatedAddresses>
}

const DeleteAddressModal = ({ mutate }: Props) => {
    const { addressBlockGroupId, addressBlockId } = useParams({
        strict: false,
    }) as { addressBlockGroupId: string; addressBlockId: string }

    const { open, data: address, close } = useModal(useAddressModal, 'delete')

    const { mutate: deleteAddressTrigger, isPending: isMutating } = useMutation(
        {
            mutationFn: async () => {
                if (!address) return

                await deleteAddress(
                    Number(addressBlockGroupId),
                    Number(addressBlockId),
                    address.id
                )

                await mutate(data => {
                    if (!data) return
                    return {
                        ...data,
                        items: data.items.filter(
                            item => item.id !== address.id
                        ),
                    }
                }, false)

                close()
                toast.add({ title: 'Address deleted', type: 'success' })
            },
            onError: () => {
                toast.add({
                    title: "Couldn't delete the address",
                    type: 'error',
                })
            },
        }
    )

    return (
        <ResponsiveDialog open={open} onOpenChange={open => !open && close()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        Delete {address?.ip}?
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        {address?.serverId ? (
                            <>
                                Deleting this address takes it away from{' '}
                                <bdi>
                                    {address.server?.name ?? 'its server'}
                                </bdi>{' '}
                                and removes it from the block.
                            </>
                        ) : (
                            'Deleting this address removes it from the block.'
                        )}
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogFooter>
                    <ResponsiveDialogClose
                        render={
                            <Button variant={'ghost'} type={'button'}>
                                Cancel
                            </Button>
                        }
                    />
                    <Button
                        variant={'destructive'}
                        onClick={() => deleteAddressTrigger()}
                        loading={isMutating}
                    >
                        Delete
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DeleteAddressModal
