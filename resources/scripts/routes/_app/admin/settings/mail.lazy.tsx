import Can from '@/features/auth/components/Can.tsx'
import {
    type MailSettingsForm,
    mailSettingsQuery,
    mailSettingsSchema,
    testMailSettings,
    updateMailSettings,
    useMailSettings,
} from '@/features/settings/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { i18n } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { CheckboxForm, InputForm, SelectForm } from '@/components/ui/Forms'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const ENCRYPTION_ITEMS = [
    { value: 'tls', label: msg`STARTTLS (port 587)` },
    { value: 'ssl', label: msg`Implicit TLS (port 465)` },
    { value: 'none', label: msg`None (port 25)` },
]

/** The usual port of each, which the names above give. */
const USUAL_PORTS: Record<MailSettingsForm['encryption'], number> = {
    tls: 587,
    ssl: 465,
    none: 25,
}

const EMPTY_FORM: MailSettingsForm = {
    host: '',
    port: 587,
    username: '',
    password: '',
    encryption: 'tls',
    acceptSelfSignedCertificate: false,
    fromAddress: '',
    fromName: '',
}

/** What the server says went wrong: a refused password and a closed port have different fixes. */
const transportError = (error: unknown): string => {
    const message = (
        error as { response?: { data?: { message?: string } } } | undefined
    )?.response?.data?.message

    return message || t`The test message could not be sent.`
}

const MailSettingsPage = () => {
    const { data: settings, isLoading } = useMailSettings()
    const mutateSettings = useQueryMutator(mailSettingsQuery().queryKey)

    const form = useForm<MailSettingsForm>({
        resolver: zodResolver(mailSettingsSchema),
        defaultValues: EMPTY_FORM,
    })

    useEffect(() => {
        if (!settings) return

        form.reset({
            host: settings.host,
            port: settings.port,
            username: settings.username,
            // Always blank: the API is write-only on this field, so there is
            // nothing to put here. Leaving it alone keeps the stored secret.
            password: '',
            encryption: settings.encryption,
            acceptSelfSignedCertificate: settings.acceptSelfSignedCertificate,
            fromAddress: settings.fromAddress,
            fromName: settings.fromName,
        })
    }, [form, settings])

    // Picking an encryption picks its usual port, unless the port is one the
    // admin typed.
    useEffect(() => {
        let previous = form.getValues('encryption')

        const subscription = form.watch((values, { name, type }) => {
            const encryption = values.encryption ?? previous

            // `change` is the select. The saved settings arriving have no type.
            if (
                name === 'encryption' &&
                type === 'change' &&
                Number(values.port) === USUAL_PORTS[previous]
            ) {
                form.setValue('port', USUAL_PORTS[encryption], {
                    shouldDirty: true,
                    shouldValidate: true,
                })
            }

            previous = encryption
        })

        return () => subscription.unsubscribe()
    }, [form])

    const isEncrypted = form.watch('encryption') !== 'none'

    // Sending the password key at all is what distinguishes "keep what is stored"
    // from "clear it", so it has to come from whether the field was edited rather
    // than from its value.
    const passwordTouched = () => form.getFieldState('password').isDirty

    const { mutateAsync: save } = useMutation({
        mutationFn: updateMailSettings,
        onSuccess: async updated => {
            await mutateSettings(() => updated)
            form.resetField('password', { defaultValue: '' })
            toast.add({ title: t`Mail settings updated`, type: 'success' })
        },
    })

    const { mutateAsync: sendTest, isPending: isTesting } = useMutation({
        mutationFn: testMailSettings,
    })

    const submit = async (payload: MailSettingsForm) => {
        try {
            await save({ payload, includePassword: passwordTouched() })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: t`Couldn't update mail settings`,
                    type: 'error',
                })
            }
        }
    }

    const test = async () => {
        // Validate first: a test that fails because the form is half-filled would
        // read as a broken relay.
        if (!(await form.trigger())) return

        try {
            const { recipient } = await sendTest({
                payload: form.getValues(),
                includePassword: passwordTouched(),
            })

            toast.add({
                title: t`Test message sent to ${recipient}`,
                type: 'success',
            })
        } catch (e) {
            if (handleFormErrors(e, form.setError)) return

            toast.add({
                title: t`Couldn't send the test message`,
                description: transportError(e),
                type: 'error',
            })
        }
    }

    /*
     * No status banner and no "not configured" chip. An empty host *is* not
     * configured, so a label above the form only restates the field below it.
     * The place that warning earns its weight is the screen where unconfigured
     * mail costs someone something; see MailNotConfiguredAlert.
     */
    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>
                <Trans>Mail</Trans>
            </Heading>
            {isLoading ? (
                <Skeleton className={'rounded-tray h-96'} />
            ) : (
                <Form {...form} permission='settings.manage'>
                    {/* One form across both trays: a single save, on the
                        page under them. The test send is the Sender tray's
                        own action and stays in its footer. */}
                    <form
                        noValidate
                        className={'flex flex-col gap-5'}
                        onSubmit={form.handleSubmit(submit)}
                    >
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    <Trans>SMTP server</Trans>
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                <FieldGroup>
                                    <InputForm
                                        name={'host'}
                                        technical
                                        label={t`Host`}
                                        placeholder={'smtp.example.com'}
                                    />
                                    {/* Encryption picks the usual port, so
                                        the two sit together. */}
                                    <div
                                        className={
                                            'grid items-start gap-3 sm:grid-cols-2'
                                        }
                                    >
                                        <SelectForm
                                            name={'encryption'}
                                            label={t`Encryption`}
                                            items={ENCRYPTION_ITEMS.map(
                                                item => ({
                                                    ...item,
                                                    label: i18n._(item.label),
                                                })
                                            )}
                                        />
                                        <InputForm
                                            name={'port'}
                                            label={t`Port`}
                                            type={'number'}
                                            inputMode={'numeric'}
                                        />
                                    </div>
                                    {isEncrypted && (
                                        <CheckboxForm
                                            name={'acceptSelfSignedCertificate'}
                                            label={t`Accept a self-signed certificate`}
                                            description={t`Mail is still encrypted, but the panel no longer checks that this is your mail server.`}
                                        />
                                    )}
                                    <div
                                        className={
                                            'grid items-start gap-3 sm:grid-cols-2'
                                        }
                                    >
                                        <InputForm
                                            name={'username'}
                                            technical
                                            label={t`Username`}
                                            autoComplete={'off'}
                                        />
                                        <InputForm
                                            name={'password'}
                                            label={t`Password`}
                                            type={'password'}
                                            autoComplete={'new-password'}
                                            placeholder={
                                                settings?.passwordSet
                                                    ? '••••••••••••'
                                                    : undefined
                                            }
                                            description={
                                                settings?.passwordSet
                                                    ? t`Leave blank to keep the current password.`
                                                    : undefined
                                            }
                                        />
                                    </div>
                                </FieldGroup>
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    <Trans>Sender</Trans>
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                <div className={'grid gap-3 sm:grid-cols-2'}>
                                    <InputForm
                                        name={'fromAddress'}
                                        technical
                                        label={t`From address`}
                                        placeholder={'panel@example.com'}
                                    />
                                    <InputForm
                                        name={'fromName'}
                                        label={t`From name`}
                                        placeholder={'Convoy'}
                                    />
                                </div>
                            </CardContent>
                            <CardFooter>
                                <Can permission='settings.manage'>
                                    <Button
                                        type={'button'}
                                        variant={'outline'}
                                        loading={isTesting}
                                        onClick={test}
                                    >
                                        <Trans>Send test email</Trans>
                                    </Button>
                                </Can>
                            </CardFooter>
                        </Card>

                        <div className={'flex justify-end'}>
                            <FormButton disabled={!form.formState.isDirty}>
                                <Trans>Save changes</Trans>
                            </FormButton>
                        </div>
                    </form>
                </Form>
            )}
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/settings/mail')({
    component: MailSettingsPage,
})
