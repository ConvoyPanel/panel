import { login } from '@/features/auth/api.ts'
import LoginWithPasskeyButton from '@/features/auth/components/LoginWithPasskeyButton.tsx'
import OAuthProviderButtons from '@/features/auth/components/OAuthProviderButtons.tsx'
import { oauthErrorMessage, oauthProviders } from '@/features/auth/oauth.ts'
import {
    PASSKEY_AUTOFILL_AUTOCOMPLETE,
    usePasskeyAutofill,
} from '@/features/auth/passkeys.ts'
import { passwordResetsEnabled } from '@/features/auth/password-reset.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { useEffect } from 'react'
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
    email: z.string().email(),
    password: z.string().min(1, 'Password is required'),
})

const Login = () => {
    const {
        redirect,
        oauth_error: oauthError,
        oauth_link: oauthLink,
        email,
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

            await navigate({
                to: redirect ? `/${redirect.slice(1)}` : '/',
            })
        } catch {
            form.setError('email', {
                message: 'Invalid email or password',
            })
            form.setError('password', {
                message: 'Invalid email or password',
            })
        }
    }

    return (
        <>
            <CardHeader>
                <CardTitle as={'h1'}>Sign in</CardTitle>
                {linkingProvider && (
                    <CardDescription>
                        This email already has a Convoy account. Sign in to link{' '}
                        {linkingProvider.label} to it.
                    </CardDescription>
                )}
            </CardHeader>
            <Form {...form}>
                <form onSubmit={form.handleSubmit(submit)}>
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
                                    or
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
                                label={'Email'}
                                type={'email'}
                                placeholder={'you@example.com'}
                                autoComplete={PASSKEY_AUTOFILL_AUTOCOMPLETE}
                            />
                            <InputForm
                                name={'password'}
                                label={'Password'}
                                type={'password'}
                                autoComplete={'current-password'}
                                labelAction={
                                    passwordResetsEnabled() && (
                                        <Link
                                            to={'/auth/forgot-password'}
                                            className={
                                                'text-hint text-muted-foreground hover:text-foreground underline-offset-4 hover:underline'
                                            }
                                        >
                                            Forgot password?
                                        </Link>
                                    )
                                }
                            />
                        </FieldGroup>
                        {/* In the white card, not the tray footer: the footer
                            sizes its buttons for a tray (28px), and this is the
                            page's one primary, at 34px. */}
                        <FormButton className={'w-full'}>Sign in</FormButton>
                    </CardContent>
                    {/* The repair path for passkeys, which the email field
                        already offers through autofill. */}
                    <CardFooter>
                        <LoginWithPasskeyButton redirectTo={redirect} />
                    </CardFooter>
                </form>
            </Form>
        </>
    )
}

export const Route = createLazyFileRoute('/auth/(login)/login')({
    component: Login,
})
