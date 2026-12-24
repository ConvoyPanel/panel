import {
    type WebhookInput,
    createWebhook,
    updateWebhook,
    webhookQueries,
    webhookSchema,
} from '@/features/webhooks/api.ts'
import EventPicker from '@/features/webhooks/components/EventPicker.tsx'
import {
    SECRET_DESCRIPTION,
    SecretValue,
} from '@/features/webhooks/components/WebhookSecret.tsx'
import {
    ALL_EVENTS,
    type Webhook,
    webhookName,
} from '@/features/webhooks/types.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { handleFormErrors, hasFieldErrorsOutside } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import {
    Form,
    FormButton,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import { CheckboxForm, InputForm } from '@/components/ui/Forms'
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

interface Props {
    /** The webhook being edited, `'new'` for the create flow, `null` when closed. */
    target: Webhook | 'new' | null
    close: () => void
}

const valuesFor = (webhook: Webhook | null): WebhookInput => ({
    url: webhook?.url ?? '',
    description: webhook?.description ?? '',
    allEvents: webhook ? webhook.events.includes(ALL_EVENTS) : false,
    events: webhook?.events.filter(entry => entry !== ALL_EVENTS) ?? [],
    isEnabled: webhook?.isEnabled ?? true,
})

/**
 * One dialog for both create and edit. Creating ends on the signing secret,
 * the only time it is shown, the way the token create dialog ends on the token.
 */
const WebhookFormDialog = ({ target, close }: Props) => {
    const { t, i18n } = useLingui()
    const current = target === 'new' ? null : target
    const currentName = current && webhookName(current)
    const queryClient = useQueryClient()
    const mutateLists = useQueryMutator(webhookQueries.lists())
    const [secret, setSecret] = useState<string | null>(null)

    const form = useForm<WebhookInput>({
        resolver: zodResolver(webhookSchema),
        values: valuesFor(current),
    })

    const allEvents = form.watch('allEvents')
    const isPlainHttp = /^http:\/\//i.test(form.watch('url').trim())

    const { mutateAsync: save } = useMutation({
        mutationFn: (data: WebhookInput) =>
            current ? updateWebhook(current.uuid, data) : createWebhook(data),
    })

    const submit = async (data: WebhookInput) => {
        try {
            const { secret: created, ...webhook } = await save(data)

            queryClient.setQueryData(
                webhookQueries.detail(webhook.uuid).queryKey,
                webhook
            )
            if (!current && created) setSecret(created)
            await mutateLists()

            if (!current && created) {
                toast.add({ title: t`Webhook added`, type: 'success' })

                return
            }

            toast.add({ title: t`Webhook updated`, type: 'success' })
            close()
        } catch (error) {
            // A refused event comes back as `events.N`, which no field shows.
            if (
                !handleFormErrors(error, form.setError) ||
                hasFieldErrorsOutside(error, ['url', 'description', 'events'])
            ) {
                toast.add({
                    title: t`Couldn't save the webhook`,
                    type: 'error',
                })
            }
        }
    }

    const onOpenChange = (open: boolean) => {
        if (open) return

        close()
    }

    return (
        <ResponsiveDialog
            open={target !== null}
            onOpenChange={onOpenChange}
            // Cleared once the popup is gone, so the secret doesn't turn back
            // into the form on the way out.
            onOpenChangeComplete={open => !open && setSecret(null)}
        >
            <ResponsiveDialogContent className={'@container sm:max-w-2xl'}>
                {secret ? (
                    <>
                        <ResponsiveDialogHeader>
                            <ResponsiveDialogTitle>
                                <Trans>Webhook added</Trans>
                            </ResponsiveDialogTitle>
                            <ResponsiveDialogDescription>
                                {i18n._(SECRET_DESCRIPTION)}
                            </ResponsiveDialogDescription>
                        </ResponsiveDialogHeader>
                        <ResponsiveDialogBody>
                            <SecretValue secret={secret} />
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter>
                            <ResponsiveDialogClose
                                render={
                                    <Button>
                                        <Trans>Done</Trans>
                                    </Button>
                                }
                            />
                        </ResponsiveDialogFooter>
                    </>
                ) : (
                    <>
                        <ResponsiveDialogHeader>
                            <ResponsiveDialogTitle>
                                {current ? (
                                    <Trans>
                                        Edit <bdi>{currentName}</bdi>
                                    </Trans>
                                ) : (
                                    <Trans>Add webhook</Trans>
                                )}
                            </ResponsiveDialogTitle>
                        </ResponsiveDialogHeader>
                        <Form {...form}>
                            <form
                                onSubmit={form.handleSubmit(submit)}
                                className={'contents'}
                            >
                                <ResponsiveDialogBody
                                    className={'flex flex-col gap-4'}
                                >
                                    <InputForm
                                        name={'url'}
                                        label={t`URL`}
                                        type={'url'}
                                        autoComplete={'off'}
                                        placeholder={
                                            'https://example.com/webhooks/convoy'
                                        }
                                        description={
                                            isPlainHttp &&
                                            t`Without https, anyone on the way can read the deliveries, which include staff IP addresses.`
                                        }
                                    />
                                    <InputForm
                                        name={'description'}
                                        label={t`Description`}
                                        autoComplete={'off'}
                                    />
                                    <div
                                        className={'grid gap-2 @md:grid-cols-2'}
                                    >
                                        <CheckboxForm
                                            name={'isEnabled'}
                                            label={t`Enabled`}
                                        />
                                        <CheckboxForm
                                            name={'allEvents'}
                                            label={t`All events`}
                                        />
                                    </div>
                                    {!allEvents && (
                                        <FormField
                                            name={'events'}
                                            render={({ field, formState }) => (
                                                <FormItem>
                                                    <FormLabel>
                                                        <Trans>Events</Trans>
                                                    </FormLabel>
                                                    {/* Unchanged while saving,
                                                        but not disabled: see
                                                        InputForm. */}
                                                    <EventPicker
                                                        value={field.value}
                                                        onChange={value =>
                                                            !formState.isSubmitting &&
                                                            field.onChange(
                                                                value
                                                            )
                                                        }
                                                    />
                                                    <FormMessage />
                                                </FormItem>
                                            )}
                                        />
                                    )}
                                </ResponsiveDialogBody>
                                <ResponsiveDialogFooter>
                                    <ResponsiveDialogClose
                                        render={
                                            <Button
                                                variant={'ghost'}
                                                type={'button'}
                                            >
                                                <Trans>Cancel</Trans>
                                            </Button>
                                        }
                                    />
                                    <FormButton>
                                        {current ? t`Save` : t`Add webhook`}
                                    </FormButton>
                                </ResponsiveDialogFooter>
                            </form>
                        </Form>
                    </>
                )}
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default WebhookFormDialog
