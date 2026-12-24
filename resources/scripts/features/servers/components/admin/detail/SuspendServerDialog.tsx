import { useSuspendServer } from '@/features/servers/admin/api.ts'
import { useMailConfigured } from '@/features/settings/components/MailNotConfiguredAlert.tsx'
import type { Server } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { setFormError } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { Form, FormButton } from '@/components/ui/Form'
import { CheckboxItemForm, InputForm } from '@/components/ui/Forms'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const MAX_REASON = 500

const schema = z.object({
    reason: z
        .string()
        .trim()
        .max(MAX_REASON, {
            error: () => t`Use ${MAX_REASON} characters or fewer`,
        }),
    sendEmail: z.boolean(),
})

type SuspendInput = z.infer<typeof schema>

const defaults: SuspendInput = { reason: '', sendEmail: true }

interface Props {
    server: Server
    open: boolean
    onOpenChange: (open: boolean) => void
}

/** Suspends a server, with a reason for its owner. */
const SuspendServerDialog = ({ server, open, onOpenChange }: Props) => {
    const name = isolate(server.name)
    const { mutateAsync: suspend } = useSuspendServer()
    // Undefined for a role that can't see the settings: the API doesn't send
    // an email it has no way to send.
    const canEmail = useMailConfigured() !== false

    const form = useForm<SuspendInput>({
        resolver: zodResolver(schema),
        defaultValues: defaults,
    })

    useEffect(() => {
        if (open) form.reset(defaults)
    }, [open, form])

    const submit = async ({ reason, sendEmail }: SuspendInput) => {
        try {
            await suspend({
                uuid: server.uuid,
                reason,
                sendEmail: canEmail && sendEmail,
            })
            onOpenChange(false)
            toast.add({ title: t`Suspended ${name}`, type: 'success' })
        } catch (e) {
            setFormError(form, e, t`Couldn’t suspend the server`)
        }
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>{t`Suspend ${name}?`}</ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            The server is stopped without shutting down, and its
                            owner can’t use it until it’s unsuspended. Anything
                            on it that isn’t saved is lost.
                        </Trans>
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form
                        noValidate
                        onSubmit={form.handleSubmit(submit)}
                        className={'contents'}
                    >
                        <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                            <InputForm
                                name={'reason'}
                                label={t`Reason`}
                                autoComplete={'off'}
                                description={t`Optional. The owner sees this.`}
                            />
                            {canEmail && (
                                <CheckboxItemForm
                                    name={'sendEmail'}
                                    label={t`Email the owner`}
                                />
                            )}
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton variant={'destructive'}>
                                <Trans>Suspend</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default SuspendServerDialog
