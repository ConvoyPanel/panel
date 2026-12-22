import AuthSetting from '@/features/account/components/AuthSetting.tsx'
import { updatePassword } from '@/features/account/password/api.ts'
import useAfterClose from '@/hooks/use-after-close.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { PASSWORD_MAX_BYTES, PASSWORD_MIN_LENGTH } from '@/utils/password.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import PasswordStrengthIndicator from '@/components/ui/Password/PasswordStrengthIndicator.tsx'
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

const schema = z
    .object({
        currentPassword: z.string().min(1, { error: () => t`Required` }),
        password: z
            .string()
            .min(PASSWORD_MIN_LENGTH, {
                error: () =>
                    t`Must be at least ${PASSWORD_MIN_LENGTH} characters`,
            })
            .refine(
                pwd =>
                    new TextEncoder().encode(pwd).length <= PASSWORD_MAX_BYTES,
                { error: () => t`Must be at most ${PASSWORD_MAX_BYTES} bytes` }
            ),
        passwordConfirmation: z.string().min(1, { error: () => t`Required` }),
    })
    .refine(data => data.password === data.passwordConfirmation, {
        error: () => t`Passwords don't match`,
        path: ['passwordConfirmation'],
    })

const PasswordChangeDialog = () => {
    const [open, setOpen] = useState(false)

    const form = useForm({
        resolver: zodResolver(schema),
        defaultValues: {
            currentPassword: '',
            password: '',
            passwordConfirmation: '',
        },
    })

    const password = form.watch('password')

    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const submit = async (data: z.infer<typeof schema>) => {
        try {
            await updatePassword(data)
            afterClose(() => form.reset())
            setOpen(false)
            toast.add({ title: t`Password updated`, type: 'success' })
        } catch (error) {
            if (!handleFormErrors(error, form.setError)) {
                toast.add({
                    title: t`Couldn't change the password`,
                    type: 'error',
                })
            }
        }
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={setOpen}
            onOpenChangeComplete={onOpenChangeComplete}
        >
            <AuthSetting
                title={t`Password`}
                action={
                    <ResponsiveDialogTrigger
                        render={
                            <Button variant={'outline'} size={'sm'}>
                                <Trans>Change</Trans>
                            </Button>
                        }
                    />
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Change password</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <InputForm
                                    label={t`Current password`}
                                    name={'currentPassword'}
                                    autoComplete='current-password'
                                    type={'password'}
                                />
                                <InputForm
                                    label={t`New password`}
                                    name={'password'}
                                    autoComplete={'new-password'}
                                    type={'password'}
                                />
                                {/* Only once there is something to grade, as
                                    on the invite and reset screens. */}
                                {password !== '' && (
                                    <PasswordStrengthIndicator
                                        password={password}
                                    />
                                )}
                                <InputForm
                                    label={t`Confirm new password`}
                                    name={'passwordConfirmation'}
                                    autoComplete={'new-password'}
                                    type={'password'}
                                />
                            </FieldGroup>
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton>
                                <Trans>Change password</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default PasswordChangeDialog
