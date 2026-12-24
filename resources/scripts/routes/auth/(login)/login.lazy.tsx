import { afterSignIn } from '@/features/auth/after-sign-in.ts'
import { login } from '@/features/auth/api.ts'
import LoginWithPasskeyButton from '@/features/auth/components/LoginWithPasskeyButton.tsx'
import OAuthProviderButtons from '@/features/auth/components/OAuthProviderButtons.tsx'
import {
    linkErrorMessage,
    oauthErrorMessage,
    oauthProviders,
} from '@/features/auth/oauth.ts'
import {
    PASSKEY_AUTOFILL_AUTOCOMPLETE,
    isOpenAtIpAddress,
    usePasskeyAutofill,
} from '@/features/auth/passkeys.ts'
import { passwordResetsEnabled } from '@/features/auth/password-reset.ts'
import { getApiErrorMessage, handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { AxiosError } from 'axios'
import { useEffect, useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import {
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import { toast } from '@/components/ui/Toast'

const schema = z.object({
    email: z.string().email({ error: () => t`Enter a valid email address` }),
    password: z.string().min(1, { error: () => t`Required` }),
})

const Login = () => {
    const {
        redirect,
        oauth_error: oauthError,
        oauth_link: oauthLink,
        link_error: linkError,
        email,
        ended,
    } = Route.useSearch()
    const navigate = Route.useNavigate()

    // Offered from inside the email field, with nothing to press first. The
    // button beside "Sign in" is what is left for the cases this cannot reach.
    usePasskeyAutofill(redirect)

    const providers = oauthProviders()
    // The provider identity this sign-in links, held by the server until the
    // account's own sign-in (password and second factor, or a passkey).
    const linkingProvider = oauthLink
        ? providers.find(provider => provider.id === oauthLink)
        : undefined
    const providerName = linkingProvider?.label

    useEffect(() => {
        if (oauthError) {
            toast.add({ title: oauthErrorMessage(oauthError), type: 'error' })
            void navigate({
                to: '/auth/login',
                search: { redirect: redirect ? redirect : undefined },
                replace: true,
            })
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [oauthError])

    const [isResetExplained, setIsResetExplained] = useState(false)

    const form = useForm({
        resolver: zodResolver(schema),
        defaultValues: {
            email: email ?? '',
            password: '',
        },
    })

    const submit = async (data: z.infer<typeof schema>) => {
        try {
            const response = await login(data)

            if (response.twoFactor) {
                await navigate({
                    to: '/auth/login/authenticator',
                    search: {
                        redirect: redirect ? redirect : undefined,
                    },
                })

                return
            }

            await navigate(await afterSignIn(redirect))
        } catch (e) {
            // The server's own message, on the email field: a wrong password, or an account that
            // is suspended or can't sign in, which it says only once the password was right.
            if (handleFormErrors(e, form.setError)) return

            const status = e instanceof AxiosError && e.response?.status

            toast.add({
                title:
                    status === 429
                        ? t`Too many attempts. Try again in a minute.`
                        : t`Couldn't sign in`,
                // The panel answers 503 when its database or Redis is down, and says which.
                description:
                    status === 503 ? getApiErrorMessage(e, '') : undefined,
                type: 'error',
            })
        }
    }

    return (
        <>
            <CardHeader>
                <CardTitle as={'h1'}>
                    <Trans>Sign in</Trans>
                </CardTitle>
                {linkError && (
                    <CardDescription role={'status'}>
                        {linkErrorMessage(linkError)}
                    </CardDescription>
                )}
                {ended && (
                    <CardDescription role={'status'}>
                        <Trans>You&apos;ve been signed out.</Trans>
                    </CardDescription>
                )}
                {linkingProvider && (
                    <CardDescription>
                        <Trans>
                            This email already has a Convoy account. Sign in to
                            link {providerName} to it.
                        </Trans>
                    </CardDescription>
                )}
            </CardHeader>
            <Form {...form}>
                <form noValidate onSubmit={form.handleSubmit(submit)}>
                    <CardContent className={'flex flex-col gap-5'}>
                        {providers.length > 0 && (
                            <div className={'flex flex-col gap-5'}>
                                {/* Providers sit above the fields: an account
                                    that signs in through one should not have to
                                    read past a form it can never submit. */}
                                <OAuthProviderButtons redirectTo={redirect} />
                                <div
                                    className={
                                        'text-hint text-faint flex items-center gap-3'
                                    }
                                >
                                    <span
                                        className={'bg-hairline h-px flex-1'}
                                        aria-hidden
                                    />
                                    <Trans>or</Trans>
                                    <span
                                        className={'bg-hairline h-px flex-1'}
                                        aria-hidden
                                    />
                                </div>
                            </div>
                        )}
                        <FieldGroup>
                            <InputForm
                                name={'email'}
                                label={t`Email`}
                                type={'email'}
                                autoFocus
                                placeholder={t`you@example.com`}
                                autoComplete={PASSKEY_AUTOFILL_AUTOCOMPLETE}
                            />
                            <InputForm
                                name={'password'}
                                label={t`Password`}
                                type={'password'}
                                autoComplete={'current-password'}
                                description={
                                    isResetExplained &&
                                    t`Your provider can reset it for you.`
                                }
                                labelAction={
                                    passwordResetsEnabled() ? (
                                        <Link
                                            to={'/auth/forgot-password'}
                                            className={
                                                'text-hint text-muted-foreground hover:text-foreground underline-offset-4 hover:underline'
                                            }
                                        >
                                            <Trans>Forgot password?</Trans>
                                        </Link>
                                    ) : (
                                        // The panel sends no reset emails.
                                        <button
                                            type={'button'}
                                            className={
                                                'text-hint text-muted-foreground hover:text-foreground cursor-pointer underline-offset-4 hover:underline'
                                            }
                                            onClick={() =>
                                                setIsResetExplained(true)
                                            }
                                        >
                                            <Trans>Forgot password?</Trans>
                                        </button>
                                    )
                                }
                            />
                        </FieldGroup>
                        {/* In the white card, not the tray footer: the footer
                            sizes its buttons for a tray (28px), and this is the
                            page's one primary, at 34px. */}
                        <FormButton className={'w-full'}>
                            <Trans>Sign in</Trans>
                        </FormButton>
                    </CardContent>
                    {/* The repair path for passkeys, which the email field
                        already offers through autofill. */}
                    {!isOpenAtIpAddress() && (
                        <CardFooter>
                            <LoginWithPasskeyButton redirectTo={redirect} />
                        </CardFooter>
                    )}
                </form>
            </Form>
        </>
    )
}

export const Route = createLazyFileRoute('/auth/(login)/login')({
    component: Login,
})
