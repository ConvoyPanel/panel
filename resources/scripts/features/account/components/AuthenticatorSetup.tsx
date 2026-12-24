import {
    type AuthenticatorQrCode,
    authenticatorQueries,
    confirmAuthenticator,
    enableAuthenticator,
    getQrCode,
    getSecretKey,
} from '@/features/account/authenticator/api.ts'
import {
    getRecoveryCodes,
    hasRecoveryCodes,
    recoveryCodeQueries,
} from '@/features/account/recovery-codes/api.ts'
import { useIdentityConfirmed } from '@/features/auth/identity/api.ts'
import { getApiErrorMessage, handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button, buttonVariants } from '@/components/ui/Button'
import CopyValue from '@/components/ui/CopyValue.tsx'
import {
    Form,
    FormButton,
    FormControl,
    FormField,
    FormItem,
    FormMessage,
} from '@/components/ui/Form'
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSeparator,
    InputOTPSlot,
} from '@/components/ui/InputOTP'
import {
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

const schema = z.object({
    code: z
        .string()
        .length(6, { error: () => t`Enter the 6-digit code from your app` }),
})

interface Props {
    /**
     * Hands back the recovery codes this flow minted, or null if the account
     * already had a set. Enabling an authenticator alongside an existing passkey
     * mints nothing — the codes are account-level and shared — so revealing the
     * old set here would present codes the user has already saved as if they
     * were new.
     */
    onEnabled: (codes: string[] | null) => void
}

/**
 * The setup itself, inside the authenticator dialog. The gate opens over it, and
 * nothing is asked of the server until the identity is confirmed.
 */
const AuthenticatorSetup = ({ onEnabled }: Props) => {
    const isIdentityConfirmed = useIdentityConfirmed()
    const queryClient = useQueryClient()
    // Setup material is fetched straight into state rather than through the
    // query cache. It belongs to ONE setup attempt: `enable` mints a new secret
    // whenever there isn't one, so a cached QR is a QR for a secret the server
    // may already have thrown away. Cached, re-opening setup painted the
    // previous attempt's QR from cache while refetching behind it — scan during
    // that window and your authenticator is seeded with a dead secret, so every
    // code it ever generates is rejected. There is no cache to go stale now.
    const [setup, setSetup] = useState<{
        qrCode: AuthenticatorQrCode
        secretKey: string
        // Whether `enable` was what minted the account's recovery codes. Read
        // before enabling, because that is the only moment the answer is
        // knowable — afterwards the account has codes either way.
        codesAreNew: boolean
    } | null>(null)

    const form = useForm({
        resolver: zodResolver(schema),
        defaultValues: { code: '' },
    })

    useEffect(() => {
        let canceled = false

        const main = async () => {
            // The confirmation can lapse and come back while the code is on
            // screen, which must not swap the key under it.
            if (!isIdentityConfirmed || setup) return

            try {
                const codesExisted = await hasRecoveryCodes()

                await enableAuthenticator()

                const [qrCode, secretKey] = await Promise.all([
                    getQrCode(),
                    getSecretKey(),
                ])

                if (canceled) {
                    return
                }

                setSetup({ qrCode, secretKey, codesAreNew: !codesExisted })
            } catch (e) {
                if (canceled) {
                    return
                }

                toast.add({
                    title: getApiErrorMessage(e, t`Couldn't start the setup`),
                    type: 'error',
                })
            }
        }

        void main()

        return () => {
            canceled = true
        }
    }, [isIdentityConfirmed])

    const { mutateAsync: confirm } = useMutation({
        mutationFn: confirmAuthenticator,
        onSuccess: async () => {
            // Enabling only minted the secret; the account is not protected
            // until this lands, which is exactly when the cached status goes
            // stale. Nothing invalidated it before, so dismissing the recovery
            // codes revealed a status still reading `enabled: false` — the
            // Enable screen again, as though the whole flow had done nothing —
            // and only a page refresh told the truth.
            await queryClient.invalidateQueries({
                queryKey: authenticatorQueries.enabled().queryKey,
            })
            // The account may have gained its first recovery codes, which is
            // what decides whether the Recovery codes row renders at all.
            await queryClient.invalidateQueries({
                queryKey: recoveryCodeQueries.all(),
            })

            // Reveal the codes only if this flow is what created them; an
            // account that already had a passkey already has (and has saved)
            // the same set.
            const codes = setup?.codesAreNew ? await getRecoveryCodes() : null

            onEnabled(codes)
        },
        onError: e => {
            // A wrong code is a 422 and handleFormErrors surfaces Fortify's own
            // wording. Anything else is NOT a wrong code — reporting it as one
            // sent people rescanning a QR when the real problem was a 500 or an
            // expired session.
            if (handleFormErrors(e, form.setError)) return

            toast.add({
                title: getApiErrorMessage(
                    e,
                    t`Couldn't check that code. Try again.`
                ),
                type: 'error',
            })
        },
    })

    const isSetupVisible = setup !== null

    return (
        <>
            <ResponsiveDialogHeader>
                <ResponsiveDialogTitle>
                    <Trans>Set up authenticator app</Trans>
                </ResponsiveDialogTitle>
                <ResponsiveDialogDescription>
                    <Trans>
                        Add the key to your authenticator app, then enter the
                        6-digit code it shows.
                    </Trans>
                </ResponsiveDialogDescription>
            </ResponsiveDialogHeader>

            <Form {...form}>
                <form onSubmit={form.handleSubmit(data => confirm(data.code))}>
                    <ResponsiveDialogBody className={'space-y-4'}>
                        {/* A phone can't scan its own screen, but it can
                                hand the key to the app. */}
                        <a
                            href={setup?.qrCode.url}
                            aria-disabled={!isSetupVisible}
                            className={buttonVariants({
                                variant: 'outline',
                                className: 'hidden w-full pointer-coarse:flex',
                            })}
                        >
                            <Trans>Open in authenticator app</Trans>
                        </a>
                        {/*
                         * This box owns the QR dimensions in both states, so
                         * the skeleton cannot drift out of sync with the
                         * real code and the dialog never resizes when the
                         * setup material lands. The SVG is stretched to fill
                         * rather than trusted at its intrinsic size — that
                         * size is set server-side by Fortify and is free to
                         * change without this file knowing.
                         *
                         * It stays white in the dark theme: a scanner needs
                         * four modules of white around the code.
                         */}
                        <div
                            className={
                                'rounded-card mx-auto size-56 bg-white p-4 [&_svg]:size-full'
                            }
                        >
                            {isSetupVisible ? (
                                <div
                                    className={'size-full'}
                                    dangerouslySetInnerHTML={{
                                        __html: setup!.qrCode.svg,
                                    }}
                                />
                            ) : (
                                <Skeleton className={'size-full'} />
                            )}
                        </div>

                        {isSetupVisible ? (
                            <>
                                <CopyValue
                                    variant={'field'}
                                    label={t`Setup key`}
                                    value={setup!.secretKey}
                                />
                                <FormField
                                    control={form.control}
                                    name={'code'}
                                    render={({ field }) => (
                                        <FormItem>
                                            <div
                                                className={
                                                    'flex justify-center'
                                                }
                                            >
                                                <FormControl>
                                                    <InputOTP
                                                        aria-label={t`Authenticator code`}
                                                        {...field}
                                                        onChange={value =>
                                                            form.setValue(
                                                                'code',
                                                                value
                                                            )
                                                        }
                                                        autoFocus
                                                        maxLength={6}
                                                    >
                                                        <InputOTPGroup>
                                                            <InputOTPSlot
                                                                index={0}
                                                            />
                                                            <InputOTPSlot
                                                                index={1}
                                                            />
                                                            <InputOTPSlot
                                                                index={2}
                                                            />
                                                        </InputOTPGroup>
                                                        <InputOTPSeparator />
                                                        <InputOTPGroup>
                                                            <InputOTPSlot
                                                                index={3}
                                                            />
                                                            <InputOTPSlot
                                                                index={4}
                                                            />
                                                            <InputOTPSlot
                                                                index={5}
                                                            />
                                                        </InputOTPGroup>
                                                    </InputOTP>
                                                </FormControl>
                                            </div>
                                            <FormMessage
                                                className={'text-center'}
                                            />
                                        </FormItem>
                                    )}
                                />
                            </>
                        ) : (
                            // Sized to match what replaces them: the key's
                            // field, and an OTP row of six 32px slots either
                            // side of a 16px separator.
                            <>
                                <Skeleton className={'h-9 w-full'} />
                                <div className={'flex justify-center'}>
                                    <Skeleton className={'h-8 w-52'} />
                                </div>
                            </>
                        )}
                    </ResponsiveDialogBody>

                    <ResponsiveDialogFooter className={'mt-4'}>
                        <ResponsiveDialogClose
                            render={
                                <Button variant={'ghost'} type={'button'}>
                                    <Trans>Cancel</Trans>
                                </Button>
                            }
                        />
                        <FormButton disabled={!isSetupVisible}>
                            <Trans>Verify</Trans>
                        </FormButton>
                    </ResponsiveDialogFooter>
                </form>
            </Form>
        </>
    )
}

export default AuthenticatorSetup
