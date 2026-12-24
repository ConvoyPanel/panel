import AuthSetting from '@/features/account/components/AuthSetting.tsx'
import PasskeyDeleteDialog from '@/features/account/components/PasskeyDeleteDialog.tsx'
import PasskeyList from '@/features/account/components/PasskeyList.tsx'
import PasskeyRenameDialog from '@/features/account/components/PasskeyRenameDialog.tsx'
import { usePasskeysModalStore } from '@/features/account/components/PasskeysContainer.tsx'
import RecoveryCodesRevealDialog from '@/features/account/components/RecoveryCodesRevealDialog.tsx'
import {
    getRegistrationOptions,
    passkeyQueries,
    verifyRegistration,
} from '@/features/account/passkeys/api.ts'
import { recoveryCodeQueries } from '@/features/account/recovery-codes/api.ts'
import { isOpenAtIpAddress } from '@/features/auth/passkeys.ts'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { startRegistration } from '@simplewebauthn/browser'
import { useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import AuthDialog from '@/components/ui/Dialog/AuthDialog.tsx'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const PasskeysMainDialog = () => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const [isMainDialogOpen, setMainDialogOpen] = useState(false)
    const [recoveryCodes, setRecoveryCodes] = useState<string[] | null>(null)
    const [registeredPasskey, setRegisteredPasskey] = useState<
        Awaited<ReturnType<typeof verifyRegistration>>['passkey'] | null
    >(null)
    const openModal = useOpenModal(usePasskeysModalStore)
    const canAdd = window.isSecureContext && !isOpenAtIpAddress()

    const [state, register] = useAsyncFunction(async () => {
        try {
            const optionsJSON = await getRegistrationOptions()

            const registrationData = await startRegistration({ optionsJSON })

            const result = await verifyRegistration(registrationData)

            await queryClient.invalidateQueries({
                queryKey: passkeyQueries.all(),
            })

            // Only the first passkey mints codes, and only then does the
            // Recovery codes row become available — its status query is what
            // decides whether that row renders at all.
            if (result.recoveryCodes) {
                await queryClient.invalidateQueries({
                    queryKey: recoveryCodeQueries.all(),
                })

                setRegisteredPasskey(result.passkey)
                setRecoveryCodes(result.recoveryCodes)
            } else {
                openModal('rename', result.passkey)
            }

            toast.add({ title: t`Passkey added`, type: 'success' })
        } catch (e) {
            // The authenticator's own failures never reach the API, so they keep
            // a local message; everything else defers to what the server said —
            // it reports *why* a passkey was rejected, and a blanket
            // "Registration failed" left the user with nothing to act on.
            const message =
                e instanceof Error && e.name === 'InvalidStateError'
                    ? t`This authenticator is already registered`
                    : getApiErrorMessage(e, t`Couldn't add the passkey`)

            toast.add({ title: message, type: 'error' })
            throw e
        }
    })

    const closeRecoveryCodes = () => {
        setRecoveryCodes(null)

        if (registeredPasskey) {
            openModal('rename', registeredPasskey)
            setRegisteredPasskey(null)
        }
    }

    return (
        <ResponsiveDialog
            open={isMainDialogOpen}
            onOpenChange={setMainDialogOpen}
        >
            <AuthSetting
                title={t`Passkeys`}
                action={
                    <ResponsiveDialogTrigger
                        render={
                            <Button variant={'outline'} size={'sm'}>
                                <Trans>Manage</Trans>
                            </Button>
                        }
                    />
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Passkeys</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>

                <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                    {/* Inline, in the body it is about: the browser refuses
                        to register a passkey outside a secure context. */}
                    {!canAdd && (
                        <Alert variant={'warning'}>
                            <AlertDescription>
                                {isOpenAtIpAddress() ? (
                                    <Trans>
                                        Passkeys need a domain name. This panel
                                        is open at an IP address.
                                    </Trans>
                                ) : (
                                    <Trans>
                                        Passkeys need HTTPS. Open the panel over
                                        HTTPS to add one.
                                    </Trans>
                                )}
                            </AlertDescription>
                        </Alert>
                    )}
                    <PasskeyList />
                </ResponsiveDialogBody>
                <ResponsiveDialogFooter>
                    <ResponsiveDialogClose
                        render={
                            <Button variant={'ghost'}>
                                <Trans>Close</Trans>
                            </Button>
                        }
                    />

                    {/* No "Recovery codes" button here any more: they are not a
                        passkey thing. They have their own row on the security
                        page; see RecoveryCodesMainDialog. What stays is the
                        one-time reveal of the codes the first passkey minted. */}
                    <Button
                        loading={state.loading}
                        onClick={register}
                        disabled={!canAdd}
                    >
                        <Trans>Add passkey</Trans>
                    </Button>
                </ResponsiveDialogFooter>
                {/* Nested inside the parent's content: Base UI gives these no
                    backdrop of their own, so the parent stays visible (scaled
                    back) underneath rather than being torn down between steps. */}
                <AuthDialog onCancel={() => setMainDialogOpen(false)} />
                <PasskeyRenameDialog />
                <PasskeyDeleteDialog />
                <RecoveryCodesRevealDialog
                    codes={recoveryCodes}
                    onClose={closeRecoveryCodes}
                />
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default PasskeysMainDialog
