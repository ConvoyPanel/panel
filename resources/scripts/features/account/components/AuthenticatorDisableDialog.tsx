import {
    authenticatorQueries,
    disableAuthenticator,
} from '@/features/account/authenticator/api.ts'
import { useAuthenticatorModalStore } from '@/features/account/components/AuthenticatorContainer.tsx'
import { recoveryCodeQueries } from '@/features/account/recovery-codes/api.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import { useQueryClient } from '@tanstack/react-query'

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

const AuthenticatorDisableDialog = () => {
    const queryClient = useQueryClient()
    const { open, close } = useModal(useAuthenticatorModalStore, 'disable')

    const [state, disable] = useAsyncFunction(async () => {
        try {
            await disableAuthenticator()

            await queryClient.invalidateQueries({
                queryKey: authenticatorQueries.enabled().queryKey,
            })
            // Dropping the last second factor clears the account's recovery
            // codes, which retires the Recovery codes row.
            await queryClient.invalidateQueries({
                queryKey: recoveryCodeQueries.all(),
            })

            toast.add({
                title: 'Authenticator app turned off',
                type: 'success',
            })

            close()
        } catch (e) {
            toast.add({
                title: "Couldn't turn off the authenticator app",
                type: 'error',
            })
            throw e
        }
    })

    return (
        <ResponsiveDialog open={open} onOpenChange={open => !open && close()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        Turn off the authenticator app?
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        Signing in with a password will no longer ask for a code
                        from the app.
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogFooter>
                    <ResponsiveDialogClose
                        render={<Button variant={'ghost'}>Cancel</Button>}
                    />
                    <Button
                        loading={state.loading}
                        variant={'destructive'}
                        onClick={disable}
                    >
                        Turn off
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default AuthenticatorDisableDialog
