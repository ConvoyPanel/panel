import { usePasskeysModalStore } from '@/features/account/components/PasskeysContainer.tsx'
import {
    deletePasskey,
    passkeyQueries,
} from '@/features/account/passkeys/api.ts'
import { recoveryCodeQueries } from '@/features/account/recovery-codes/api.ts'
import { Passkey } from '@/features/account/types.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQueryClient } from '@tanstack/react-query'

import { Button } from '@/components/ui/Button'
import {
    ResponsiveDialog,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const PasskeyDeleteDialog = () => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const {
        open: isDeleteDialogOpen,
        data: passkey,
        close,
    } = useModal(usePasskeysModalStore, 'delete')

    const [state, submit] = useAsyncFunction(
        async (currentPasskey: Passkey) => {
            try {
                await deletePasskey(currentPasskey.id)

                toast.add({ title: t`Passkey deleted`, type: 'success' })

                await queryClient.invalidateQueries({
                    queryKey: passkeyQueries.all(),
                })
                // Deleting the last passkey of an account with no authenticator
                // clears the recovery codes, which retires their row.
                await queryClient.invalidateQueries({
                    queryKey: recoveryCodeQueries.all(),
                })

                close()
            } catch (e) {
                toast.add({
                    title: t`Couldn't delete the passkey`,
                    type: 'error',
                })
                throw e
            }
        }
    )

    const name = passkey?.name

    return (
        <ResponsiveDialog
            open={isDeleteDialogOpen}
            onOpenChange={open => !open && close()}
        >
            <ResponsiveDialogContent className={'max-h-[50vh]'}>
                <ResponsiveDialogHeader className={'overflow-x-hidden'}>
                    <ResponsiveDialogTitle className={'truncate'}>
                        <Trans>
                            Delete <bdi>{name}</bdi>?
                        </Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            Deleting this passkey means it can no longer be used
                            to sign in. This can't be undone.
                        </Trans>
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>

                <ResponsiveDialogFooter className={'mt-4'}>
                    <ResponsiveDialogTrigger
                        render={
                            <Button variant={'ghost'}>
                                <Trans>Cancel</Trans>
                            </Button>
                        }
                    />
                    <Button
                        loading={state.loading}
                        variant={'destructive'}
                        onClick={() => passkey && submit(passkey)}
                    >
                        <Trans>Delete</Trans>
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default PasskeyDeleteDialog
