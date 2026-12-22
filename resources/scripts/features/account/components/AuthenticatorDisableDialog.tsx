import {
    authenticatorQueries,
    disableAuthenticator,
} from '@/features/account/authenticator/api.ts'
import { useAuthenticatorModalStore } from '@/features/account/components/AuthenticatorContainer.tsx'
import { recoveryCodeQueries } from '@/features/account/recovery-codes/api.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import { Trans, useLingui } from '@lingui/react/macro'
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
    const { t } = useLingui()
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
                title: t`Authenticator app turned off`,
                type: 'success',
            })

            close()
        } catch (e) {
            toast.add({
                title: t`Couldn't turn off the authenticator app`,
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
                        <Trans>Turn off the authenticator app?</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            Signing in with a password will no longer ask for a
                            code from the app.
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
                        loading={state.loading}
                        variant={'destructive'}
                        onClick={disable}
                    >
                        <Trans>Turn off</Trans>
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default AuthenticatorDisableDialog
