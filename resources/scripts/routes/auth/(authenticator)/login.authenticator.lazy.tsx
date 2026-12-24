import { afterSignIn } from '@/features/auth/after-sign-in.ts'
import {
    getSecondFactorPasskeyOptions,
    useSecondFactorMethods,
    verifyAuthenticatorChallenge,
    verifySecondFactorPasskey,
} from '@/features/auth/api.ts'
import { isPasskeyDismissal } from '@/features/auth/passkeys.ts'
import { getApiErrorReason, handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import {
    WebAuthnAbortService,
    startAuthentication,
} from '@simplewebauthn/browser'
import { IconFingerprint } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useEffect, useRef } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import {
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import {
    Form,
    FormButton,
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSeparator,
    InputOTPSlot,
} from '@/components/ui/InputOTP'
import Spinner from '@/components/ui/Spinner.tsx'
import { toast } from '@/components/ui/Toast'

const otpSchema = z.object({
    type: z.literal('code'),
    code: z.string().length(6, { error: () => t`Invalid code` }),
})

const recoverySchema = z.object({
    type: z.literal('recovery'),
    recoveryCode: z
        .string()
        .length(21, { error: () => t`Invalid recovery code` }),
})

const passkeySchema = z.object({ type: z.literal('passkey') })

const schema = z.discriminatedUnion('type', [
    otpSchema,
    recoverySchema,
    passkeySchema,
])

const Authenticator = () => {
    const { redirect } = Route.useSearch()
    const navigate = Route.useNavigate()
    const { data: methods } = useSecondFactorMethods()
    const form = useForm<z.input<typeof schema>>({
        resolver: zodResolver(schema),
        defaultValues: {
            type: 'code',
            code: '',
            recoveryCode: '',
        } as z.input<typeof schema>,
    })

    const oldAddress = methods?.oldPasskeyAddress
    const type = form.watch('type')
    const code = form.watch('code')

    const finishLogin = async () => {
        await navigate(await afterSignIn(redirect))
    }

    const { mutate: authenticateWithPasskey, isPending: isPasskeyPending } =
        useMutation({
            mutationFn: async () => {
                const optionsJSON = await getSecondFactorPasskeyOptions()
                const response = await startAuthentication({ optionsJSON })

                await verifySecondFactorPasskey(response)
            },
            onSuccess: finishLogin,
            onError: e => {
                // A closed sheet drops straight to whatever else this account
                // has, rather than leaving the user on a screen whose only
                // control re-opens the dialog they just dismissed.
                if (methods?.authenticator) {
                    form.setValue('type', 'code')
                } else if (methods?.recovery) {
                    form.setValue('type', 'recovery')
                }

                if (isPasskeyDismissal(e)) return

                toast.add({
                    title: t`Couldn't verify the passkey`,
                    type: 'error',
                })
            },
        })

    const submit = async (_data: any) => {
        const data = _data as z.infer<typeof schema>
        try {
            if (data.type === 'code') {
                await verifyAuthenticatorChallenge({
                    code: data.code,
                })
            } else if (data.type === 'recovery') {
                await verifyAuthenticatorChallenge({
                    recoveryCode: data.recoveryCode,
                })
            } else {
                return
            }

            await finishLogin()

            if (data.type === 'recovery') {
                toast.add({
                    title: t`That recovery code is used up`,
                    description: oldAddress
                        ? t`A new one took its place. You find it in your account's security settings, where you can also add a passkey for this address.`
                        : t`A new one took its place. You find it, and your authenticator app, in your account's security settings.`,
                    timeout: 20_000,
                })
            }
        } catch (e) {
            const isRefused = handleFormErrors(e, form.setError)

            // Left in place, every key typed over the old code would send
            // another wrong one.
            if (data.type === 'code') {
                form.setValue('code', '')
                if (isRefused) {
                    form.setError('code', {
                        message: t`That code didn't work. Enter the one your app shows now.`,
                    })
                }
            }
            if (isRefused) return

            toast.add({
                title: t`Couldn't verify the code`,
                description: getApiErrorReason(e),
                type: 'error',
            })
        }
    }

    const alternatives = {
        recovery: type !== 'recovery' && !!methods?.recovery,
        code: type !== 'code' && !!methods?.authenticator,
        passkey: type !== 'passkey' && !!methods?.passkey,
    }

    useEffect(() => {
        if (type === 'code' && code.length === 6) {
            form.handleSubmit(submit)()
        }
    }, [code, type])

    // Asking the browser is the whole step, so it happens on arrival. The ref
    // keeps it to one prompt per visit: a sheet that reopens itself after a
    // deliberate cancel is a trap, and React's development double-mount would
    // otherwise abort the first ceremony with a second.
    const prompted = useRef(false)

    useEffect(() => {
        if (!methods || prompted.current) return

        if (!methods.passkey) {
            if (!methods.authenticator) form.setValue('type', 'recovery')

            return
        }

        prompted.current = true
        form.setValue('type', 'passkey')
        authenticateWithPasskey()

        return () => WebAuthnAbortService.cancelCeremony()
        // Primitives, not `methods`: a refetch hands back a new object, and the
        // cleanup above would cancel the ceremony this effect had just opened.
    }, [methods?.passkey, methods?.authenticator])

    return (
        <>
            <CardHeader>
                <CardTitle as={'h1'}>
                    <Trans>Two-factor authentication</Trans>
                </CardTitle>
            </CardHeader>
            <Form {...form}>
                <form noValidate onSubmit={form.handleSubmit(submit)}>
                    <CardContent className={'flex flex-col gap-5'}>
                        {type === 'code' ? (
                            <FormField
                                control={form.control}
                                name={'code'}
                                render={({ field }) => {
                                    const { onChange, ...restField } = field

                                    return (
                                        <FormItem>
                                            <FormLabel>
                                                <Trans>
                                                    Code from your authenticator
                                                    app
                                                </Trans>
                                            </FormLabel>
                                            <FormControl>
                                                <InputOTP
                                                    onChange={e =>
                                                        form.setValue('code', e)
                                                    }
                                                    {...restField}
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
                                            <FormMessage />
                                        </FormItem>
                                    )
                                }}
                            />
                        ) : type === 'recovery' ? (
                            <>
                                {oldAddress && !methods.authenticator && (
                                    <p>
                                        <Trans>
                                            Your passkey only works on{' '}
                                            {oldAddress}, this panel's old
                                            address. Sign in with a recovery
                                            code. If you have none, ask your
                                            administrator to turn two-factor
                                            off.
                                        </Trans>
                                    </p>
                                )}
                                <InputForm
                                    name={'recoveryCode'}
                                    technical
                                    label={t`Recovery code`}
                                    autoComplete={'one-time-code'}
                                    autoFocus
                                />
                            </>
                        ) : (
                            <div className={'flex items-center gap-3'}>
                                <span
                                    className={
                                        'bg-hover text-muted-foreground rounded-tile grid size-8 shrink-0 place-items-center'
                                    }
                                    aria-hidden
                                >
                                    {isPasskeyPending ? (
                                        <Spinner className={'size-4'} />
                                    ) : (
                                        <IconFingerprint className={'size-4'} />
                                    )}
                                </span>
                                <p className={'text-foreground'}>
                                    {isPasskeyPending
                                        ? t`Waiting for your passkey`
                                        : t`Confirm with your passkey`}
                                </p>
                            </div>
                        )}
                        {/* The step's one primary, in the white card at 34px.
                            A code submits itself at the sixth digit, so it has
                            none. */}
                        {type === 'recovery' && (
                            <FormButton className={'w-full'}>
                                <Trans>Continue</Trans>
                            </FormButton>
                        )}
                        {type === 'passkey' && (
                            <Button
                                type={'button'}
                                className={'w-full'}
                                loading={isPasskeyPending}
                                onClick={() => authenticateWithPasskey()}
                            >
                                <Trans>Try again</Trans>
                            </Button>
                        )}
                    </CardContent>
                    {/* The other ways in this account has, as 28px ghost
                        buttons in the tray. */}
                    {(alternatives.recovery ||
                        alternatives.code ||
                        alternatives.passkey) && (
                        <CardFooter>
                            {alternatives.recovery && (
                                <Button
                                    type={'button'}
                                    variant={'ghost'}
                                    onClick={() =>
                                        form.setValue('type', 'recovery')
                                    }
                                >
                                    <Trans>Use a recovery code</Trans>
                                </Button>
                            )}
                            {alternatives.code && (
                                <Button
                                    type={'button'}
                                    variant={'ghost'}
                                    onClick={() =>
                                        form.setValue('type', 'code')
                                    }
                                >
                                    <Trans>Use a code</Trans>
                                </Button>
                            )}
                            {alternatives.passkey && (
                                <Button
                                    type={'button'}
                                    variant={'ghost'}
                                    onClick={() =>
                                        form.setValue('type', 'passkey')
                                    }
                                >
                                    <Trans>Use a passkey</Trans>
                                </Button>
                            )}
                        </CardFooter>
                    )}
                </form>
            </Form>
        </>
    )
}

export const Route = createLazyFileRoute(
    '/auth/(authenticator)/login/authenticator'
)({
    component: Authenticator,
})
