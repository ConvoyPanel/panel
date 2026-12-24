import {
    nameserverSettingsQuery,
    nameserverSettingsSchema,
    updateNameserverSettings,
    useNameserverSettings,
} from '@/features/settings/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { getApiErrorReason, handleFormErrors } from '@/utils/http.ts'
import { formatNameservers } from '@/utils/nameservers.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const NameserverSettingsPage = () => {
    const { t } = useLingui()
    const { data: settings, isLoading } = useNameserverSettings()
    const mutateSettings = useQueryMutator(nameserverSettingsQuery().queryKey)

    const form = useForm<z.infer<typeof nameserverSettingsSchema>>({
        resolver: zodResolver(nameserverSettingsSchema),
        defaultValues: { ipv4: '', ipv6: '' },
    })

    useEffect(() => {
        if (!settings) return

        form.reset({
            ipv4: formatNameservers(settings.ipv4),
            ipv6: formatNameservers(settings.ipv6),
        })
    }, [form, settings])

    const { mutateAsync: save } = useMutation({
        mutationFn: updateNameserverSettings,
        onSuccess: async updated => {
            await mutateSettings(() => updated)
            toast.add({ title: t`Nameservers updated`, type: 'success' })
        },
    })

    const submit = async (data: z.infer<typeof nameserverSettingsSchema>) => {
        try {
            await save(data)
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: t`Couldn’t update the nameservers`,
                    description: getApiErrorReason(e),
                    type: 'error',
                })
            }
        }
    }

    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>
                <Trans>Nameservers</Trans>
            </Heading>
            {isLoading || !settings ? (
                <Skeleton className={'rounded-tray h-64'} />
            ) : (
                <Form {...form} permission='settings.manage'>
                    <form
                        noValidate
                        onSubmit={form.handleSubmit(submit)}
                        className={'flex flex-col gap-5'}
                    >
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    <Trans>New servers</Trans>
                                </CardTitle>
                                <CardDescription>
                                    <Trans>
                                        Used when neither the pool nor the node
                                        has nameservers.
                                    </Trans>
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <FieldGroup>
                                    <InputForm
                                        name={'ipv4'}
                                        technical
                                        label={t`IPv4`}
                                        className={'font-mono'}
                                        description={t`Up to 3, separated by spaces.`}
                                    />
                                    <InputForm
                                        name={'ipv6'}
                                        technical
                                        label={t`IPv6`}
                                        className={'font-mono'}
                                        description={t`Up to 3, separated by spaces. Servers without IPv4 get only these.`}
                                    />
                                </FieldGroup>
                            </CardContent>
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

export const Route = createLazyFileRoute('/_app/admin/settings/nameservers')({
    component: NameserverSettingsPage,
})
