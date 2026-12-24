import {
    resetLinkQuery,
    resetPassword,
} from '@/features/auth/password-reset.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { PASSWORD_MAX_BYTES, PASSWORD_MIN_LENGTH } from '@/utils/password.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconLinkOff } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { createLazyFileRoute, useNavigate } from '@tanstack/react-router'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import {
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import PasswordStrengthIndicator from '@/components/ui/Password/PasswordStrengthIndicator.tsx'
import { toast } from '@/components/ui/Toast'

/** Mirrors App\Rules\PasswordPolicy, the same as the invite screen. */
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

const ResetPassword = () => {
    const { token } = Route.useParams()
    const { email } = Route.useSearch()
    const navigate = useNavigate()
    const {
        data: valid,
        isError,
        refetch,
    } = useQuery(resetLinkQuery(token, email))

    const form = useForm<z.infer<typeof schema>>({
        resolver: zodResolver(schema),
        defaultValues: { password: '' },
    })

    const password = form.watch('password')

    const submit = async (data: z.infer<typeof schema>) => {
        try {
            await resetPassword(token, email, data.password)

            toast.add({ title: t`Password reset`, type: 'success' })

            // Don't sign them in here. The reset link only proves they can
            // read the email, so two-factor still has to happen at sign-in.
            await navigate({ to: '/auth/login' })
        } catch (error) {
            if (!handleFormErrors(error, form.setError)) {
                // The link was used or expired while the form was open.
                // Refetching shows the expired screen instead.
                await refetch()
            }
        }
    }

    if (isError || !valid) {
        return (
            <CardContent>
                <SimpleEmptyState
                    illustration={'none'}
                    icon={IconLinkOff}
                    title={t`Reset link no longer valid`}
                    headingLevel={1}
                    action={
                        <Button
                            variant={'outline'}
                            onClick={() =>
                                navigate({ to: '/auth/forgot-password' })
                            }
                        >
                            <Trans>Request a new link</Trans>
                        </Button>
                    }
                />
            </CardContent>
        )
    }

    return (
        <>
            {/* The address is the account's identity line. */}
            <CardHeader>
                <CardTitle as={'h1'}>
                    <Trans>Choose a new password</Trans>
                </CardTitle>
                <CardDescription>{email}</CardDescription>
            </CardHeader>
            <Form {...form}>
                <form noValidate onSubmit={form.handleSubmit(submit)}>
                    {/* Hidden email field so password managers save the new
                        password under the right account. */}
                    <input
                        type={'email'}
                        name={'email'}
                        value={email}
                        autoComplete={'username'}
                        readOnly
                        hidden
                    />
                    <CardContent className={'flex flex-col gap-5'}>
                        <FieldGroup>
                            <InputForm
                                name={'password'}
                                label={t`New password`}
                                description={t`Resetting it signs you out everywhere and deletes your API keys.`}
                                type={'password'}
                                autoComplete={'new-password'}
                                autoFocus
                            />
                            {password !== '' && (
                                <PasswordStrengthIndicator
                                    password={password}
                                />
                            )}
                        </FieldGroup>
                        <FormButton className={'w-full'}>
                            <Trans>Reset password</Trans>
                        </FormButton>
                    </CardContent>
                </form>
            </Form>
        </>
    )
}

export const Route = createLazyFileRoute(
    '/auth/(password-reset)/reset-password/$token'
)({
    component: ResetPassword,
})
