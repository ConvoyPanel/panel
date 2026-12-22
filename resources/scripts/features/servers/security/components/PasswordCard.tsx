import { useIdentityConfirmed } from '@/features/auth/identity/api.ts'
import { useServer } from '@/features/servers/detail/api.ts'
import {
    type PasswordInput,
    passwordSchema,
    updateServerPassword,
} from '@/features/servers/security/api.ts'
import { handleFormErrors } from '@/utils/http.ts'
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
import { toast } from '@/components/ui/Toast'

interface Props {
    uuid: string
}

const defaultValues: PasswordInput = { password: '', passwordConfirmation: '' }

const PasswordCard = ({ uuid }: Props) => {
    const { t } = useLingui()
    // A guest imported without an image has no OS on record and keeps the Linux wording.
    const { data: server } = useServer(uuid)
    const isWindows = server?.image?.isWindows ?? false
    const title = isWindows ? t`Administrator password` : t`Root password`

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
                    ? {
                          title: isWindows
                              ? t`Administrator password updated`
                              : t`Root password updated`,
                          type: 'success',
                      }
                    : {
                          title: isWindows
                              ? t`Administrator password saved`
                              : t`Root password saved`,
                          description: t`It takes effect the next time the server starts.`,
                          type: 'success',
                      }
            )
            form.reset(defaultValues)
        },
        onError: e => {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: isWindows
                        ? t`Couldn't update the administrator password`
                        : t`Couldn't update the root password`,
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
                    // The form sits between the Card's flex column and its
                    // parts, so it has to carry the column itself — otherwise a
                    // card stretched to a taller neighbour leaves the surplus
                    // dead below the footer instead of under the input.
                    className={'flex flex-1 flex-col'}
                    onSubmit={form.handleSubmit(submit)}
                >
                    <CardContent className={'flex-1 space-y-2'}>
                        <InputForm
                            name={'password'}
                            label={t`New password`}
                            type={'password'}
                            autoComplete={'new-password'}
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
                            it. A running Windows guest takes it at once through
                            the guest agent, and the toast says which happened. */}
                        <span>
                            {isWindows
                                ? t`Applied now if the guest agent is running, otherwise on the next boot`
                                : t`Applied on the next boot via cloud-init`}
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
