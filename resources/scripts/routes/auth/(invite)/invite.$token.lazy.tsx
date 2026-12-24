import RecoveryCodesRevealDialog from '@/features/account/components/RecoveryCodesRevealDialog.tsx'
import {
    acceptInvite,
    acceptInviteWithPasskey,
    inviteQuery,
} from '@/features/auth/invites.ts'
import { landingPath } from '@/features/auth/landing.ts'
import {
    isOpenAtIpAddress,
    isPasskeyDismissal,
} from '@/features/auth/passkeys.ts'
import { getApiErrorMessage, handleFormErrors } from '@/utils/http.ts'
import { PASSWORD_MAX_BYTES, PASSWORD_MIN_LENGTH } from '@/utils/password.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { browserSupportsWebAuthn } from '@simplewebauthn/browser'
import { IconKey, IconMailOff } from '@tabler/icons-react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { createLazyFileRoute, useNavigate } from '@tanstack/react-router'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import {
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import PasswordStrengthIndicator from '@/components/ui/Password/PasswordStrengthIndicator.tsx'
import { toast } from '@/components/ui/Toast'

/**
 * Mirrors App\Rules\PasswordPolicy, the same way the account and admin forms do. The breach
 * check runs server-side because it needs the network, so it arrives as a field error.
 */
const schema = z.object({
    password: z
        .string()
        .min(PASSWORD_MIN_LENGTH, {
            error: () => t`Must be at least ${PASSWORD_MIN_LENGTH} characters`,
        })
        .refine(
            value =>
                new TextEncoder().encode(value).length <= PASSWORD_MAX_BYTES,
            { error: () => t`Must be at most ${PASSWORD_MAX_BYTES} bytes` }
        ),
})

const AcceptInvite = () => {
    const { token } = Route.useParams()
    const navigate = useNavigate()
    const { data: invite, isError } = useQuery(inviteQuery(token))

    const form = useForm<z.infer<typeof schema>>({
        resolver: zodResolver(schema),
        defaultValues: { password: '' },
    })

    const password = form.watch('password')

    const [recoveryCodes, setRecoveryCodes] = useState<string[] | null>(null)

    // Passkeys need HTTPS, a domain name and a browser with WebAuthn. Without
    // all three the button would always fail, so it's hidden.
    const canUsePasskey =
        window.isSecureContext &&
        !isOpenAtIpAddress() &&
        browserSupportsWebAuthn()

    const { mutate: registerPasskey, isPending: isRegistering } = useMutation({
        mutationFn: () => acceptInviteWithPasskey(token),
        onSuccess: async codes => {
            // Show the recovery codes once before leaving. If there are none,
            // go straight to the panel.
            if (codes) {
                setRecoveryCodes(codes)

                return
            }

            await navigate({ to: await landingPath() })
        },
        onError: e => {
            if (isPasskeyDismissal(e)) return

            toast.add({
                title:
                    e instanceof Error && e.name === 'InvalidStateError'
                        ? t`This authenticator is already registered`
                        : getApiErrorMessage(e, t`Couldn't add the passkey`),
                type: 'error',
            })
        },
    })

    const submit = async (data: z.infer<typeof schema>) => {
        try {
            const { twoFactor } = await acceptInvite(token, data.password)

            // An account with a second factor still has to pass it, the same
            // challenge a password login gets.
            if (twoFactor) {
                await navigate({ to: '/auth/login/authenticator' })

                return
            }

            // Redeeming signs them in, so send them to the panel rather than to a login form
            // asking for the password they typed a second ago.
            await navigate({ to: await landingPath() })
        } catch (error) {
            if (!handleFormErrors(error, form.setError)) {
                toast.add({
                    title: t`This invitation is no longer valid`,
                    type: 'error',
                })
            }
        }
    }

    /*
     * Unknown, spent and expired all arrive here identically — the server does not distinguish
     * them, so neither can this. Offering "request a new one" rather than dead-ending, because
     * an expired link with no way forward is a support ticket every time.
     */
    if (isError || !invite) {
        return (
            <CardContent>
                <SimpleEmptyState
                    illustration={'none'}
                    icon={IconMailOff}
                    title={t`Invitation no longer valid`}
                    headingLevel={1}
                    description={t`Ask an administrator for a new one.`}
                    action={
                        <Button
                            variant={'outline'}
                            onClick={() => navigate({ to: '/auth/login' })}
                        >
                            <Trans>Back to sign in</Trans>
                        </Button>
                    }
                />
            </CardContent>
        )
    }

    const { name } = invite

    return (
        <>
            {/* The address is the account's identity line, under its name. */}
            <CardHeader>
                <CardTitle as={'h1'}>
                    <Trans>
                        Welcome, <bdi>{name}</bdi>
                    </Trans>
                </CardTitle>
                <CardDescription>{invite.email}</CardDescription>
            </CardHeader>
            <Form {...form}>
                <form noValidate onSubmit={form.handleSubmit(submit)}>
                    {/* Hidden email field so password managers save the
                        password under the right account. */}
                    <input
                        type={'email'}
                        name={'email'}
                        value={invite.email}
                        autoComplete={'username'}
                        readOnly
                        hidden
                    />
                    <CardContent className={'flex flex-col gap-5'}>
                        <FieldGroup>
                            <InputForm
                                name={'password'}
                                label={t`Password`}
                                type={'password'}
                                autoComplete={'new-password'}
                                autoFocus
                            />
                            {/* Only once there is something to grade: a column of
                                red crosses under an empty box reads as a failure
                                rather than as guidance. */}
                            {password !== '' && (
                                <PasswordStrengthIndicator
                                    password={password}
                                />
                            )}
                        </FieldGroup>
                        {/* Same layout as the sign-in page: the primary full
                            width in the card, the passkey option in the tray. */}
                        <FormButton className={'w-full'}>
                            <Trans>Set password and sign in</Trans>
                        </FormButton>
                    </CardContent>
                    {canUsePasskey && (
                        <CardFooter>
                            <Button
                                type={'button'}
                                variant={'ghost'}
                                onClick={() => registerPasskey()}
                                loading={isRegistering}
                                icon={<IconKey className='size-4' />}
                            >
                                <Trans>Use a passkey instead</Trans>
                            </Button>
                        </CardFooter>
                    )}
                </form>
            </Form>
            <RecoveryCodesRevealDialog
                codes={recoveryCodes}
                onClose={async () => navigate({ to: await landingPath() })}
            />
        </>
    )
}

export const Route = createLazyFileRoute('/auth/(invite)/invite/$token')({
    component: AcceptInvite,
})
