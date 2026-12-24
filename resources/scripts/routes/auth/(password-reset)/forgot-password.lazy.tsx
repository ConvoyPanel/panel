import { requestPasswordReset } from '@/features/auth/password-reset.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconMail } from '@tabler/icons-react'
import { createLazyFileRoute, useNavigate } from '@tanstack/react-router'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import {
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import { toast } from '@/components/ui/Toast'

const schema = z.object({
    email: z.string().email({ error: () => t`Enter a valid email address` }),
})

const ForgotPassword = () => {
    const navigate = useNavigate()
    const [sentTo, setSentTo] = useState<string | null>(null)

    const form = useForm<z.infer<typeof schema>>({
        resolver: zodResolver(schema),
        defaultValues: { email: '' },
    })

    const submit = async ({ email }: z.infer<typeof schema>) => {
        try {
            await requestPasswordReset(email)
            setSentTo(email)
        } catch (error) {
            if (!handleFormErrors(error, form.setError)) {
                toast.add({
                    title: t`Couldn't send a reset link. Try again in a minute.`,
                    type: 'error',
                })
            }
        }
    }

    // The server gives the same answer for every address, so this screen
    // can't say whether an email was actually sent.
    if (sentTo) {
        return (
            <CardContent>
                <SimpleEmptyState
                    illustration={'none'}
                    icon={IconMail}
                    title={t`Check your email`}
                    headingLevel={1}
                    description={t`If ${sentTo} has an account, you'll get an email with a reset link.`}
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

    return (
        <>
            <CardHeader>
                <CardTitle as={'h1'}>
                    <Trans>Reset password</Trans>
                </CardTitle>
            </CardHeader>
            <Form {...form}>
                <form noValidate onSubmit={form.handleSubmit(submit)}>
                    <CardContent className={'flex flex-col gap-5'}>
                        <InputForm
                            name={'email'}
                            label={t`Email`}
                            type={'email'}
                            placeholder={t`you@example.com`}
                            autoComplete={'username'}
                            autoFocus
                        />
                        <FormButton className={'w-full'}>
                            <Trans>Send reset link</Trans>
                        </FormButton>
                    </CardContent>
                    <CardFooter>
                        <Button
                            type={'button'}
                            variant={'ghost'}
                            onClick={() => navigate({ to: '/auth/login' })}
                        >
                            <Trans>Back to sign in</Trans>
                        </Button>
                    </CardFooter>
                </form>
            </Form>
        </>
    )
}

export const Route = createLazyFileRoute(
    '/auth/(password-reset)/forgot-password'
)({
    component: ForgotPassword,
})
