import { useIdentityConfirmed } from '@/features/auth/identity/api.ts'
import { useServer } from '@/features/servers/detail/api.ts'
import {
    type PasswordInput,
    passwordSchema,
    updateServerPassword,
    useServerLoginAccount,
} from '@/features/servers/security/api.ts'
import { getApiErrorMessage, handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import { useForm } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import AuthDialog from '@/components/ui/Dialog/AuthDialog.tsx'
import { Form } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import NewPasswordForm from '@/components/ui/Password/NewPasswordForm.tsx'
import { toast } from '@/components/ui/Toast'

interface Props {
    uuid: string
}

const defaultValues: PasswordInput = { password: '', passwordConfirmation: '' }

const PasswordCard = ({ uuid }: Props) => {
    const { t } = useLingui()
    const { data: server } = useServer(uuid)
    const isWindows = server?.image?.isWindows ?? false
    // Cloud-init sets the password on one account, and which one is up to the image. A guest it
    // names none for gives it to its distribution's default user.
    const { data: account } = useServerLoginAccount(uuid)
    const title = account ? t`Password for ${account}` : t`Password`

    const form = useForm<PasswordInput>({
        resolver: zodResolver(passwordSchema),
        defaultValues,
    })

    // The server gates this behind a confirmed identity (UpdateAuthSettingsRequest),
    // so ask first rather than letting the submit 403 with only a toast to show for it.
    const identityConfirmed = useIdentityConfirmed()
    const [pending, setPending] = useState<PasswordInput | null>(null)

    const { mutateAsync: trigger, isPending } = useMutation({
        mutationFn: (data: PasswordInput) =>
            updateServerPassword(uuid, data.password),
        onSuccess: isApplied => {
            toast.add(
                isApplied
                    ? { title: t`Password updated`, type: 'success' }
                    : {
                          title: t`Password saved`,
                          description: t`It takes effect the next time the server restarts.`,
                          type: 'success',
                      }
            )
            form.reset(defaultValues)
        },
        onError: e => {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: t`Couldn’t update the password`,
                    description: getApiErrorMessage(e, '') || undefined,
                    type: 'error',
                })
            }
        },
    })

    // Held back until the gate below reports a confirmed identity. Confirming closes
    // <AuthDialog> on its own, so this is what resumes the submit it interrupted.
    useEffect(() => {
        if (!pending || !identityConfirmed) return

        const data = pending
        setPending(null)
        // onError already surfaces the failure; nothing awaits this one.
        void trigger(data).catch(() => {})
    }, [pending, identityConfirmed])

    const submit = async (data: PasswordInput) => {
        if (!identityConfirmed) {
            setPending(data)

            return
        }

        // onError has shown the failure.
        await trigger(data).catch(() => {})
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
            </CardHeader>
            <Form {...form}>
                <form
                    noValidate
                    // The form sits between the Card's flex column and its
                    // parts, so it has to carry the column itself — otherwise a
                    // card stretched to a taller neighbor leaves the surplus
                    // dead below the footer instead of under the input.
                    className={'flex flex-1 flex-col'}
                    onSubmit={form.handleSubmit(submit)}
                >
                    <CardContent className={'flex-1 space-y-2'}>
                        <NewPasswordForm
                            name={'password'}
                            label={t`New password`}
                            use={'server'}
                            confirmationName={'passwordConfirmation'}
                            description={
                                account === null
                                    ? t`For the image’s default user, such as debian or ubuntu.`
                                    : undefined
                            }
                        />
                        <InputForm
                            name={'passwordConfirmation'}
                            label={t`Confirm password`}
                            type={'password'}
                            autoComplete={'new-password'}
                        />
                    </CardContent>
                    <CardFooter>
                        {/* When it takes effect, beside the button that sets
                            it. The toast says which of the two happened. */}
                        <span>
                            {isWindows ? (
                                <Trans>
                                    Applies at once if the guest agent is
                                    running, otherwise on the next boot.
                                </Trans>
                            ) : (
                                <Trans>
                                    Applies at once if the guest agent is
                                    running, otherwise on the next boot. That
                                    boot also gives the server new host keys.
                                </Trans>
                            )}
                        </span>
                        <Button
                            type={'submit'}
                            // Not FormButton: the submit returns as soon as the gate
                            // goes up, and the request it is waiting to make still has
                            // to read as in flight.
                            loading={
                                form.formState.isSubmitting ||
                                pending !== null ||
                                isPending
                            }
                        >
                            <Trans>Set password</Trans>
                        </Button>
                    </CardFooter>
                </form>
            </Form>

            {/* Mounted only while a submit is waiting on it — <AuthDialog> opens
                itself whenever identity is unconfirmed, so leaving it mounted would
                raise the gate on anyone who merely opened this page. */}
            {pending !== null && (
                <AuthDialog onCancel={() => setPending(null)} />
            )}
        </Card>
    )
}

export default PasswordCard
