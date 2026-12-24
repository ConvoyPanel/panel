import PenaltyActionFields from '@/features/bandwidth/components/PenaltyActionFields.tsx'
import { BYTES_PER_MB } from '@/features/bandwidth/overage-penalty.ts'
import {
    bandwidthSettingsSchema,
    settingsQueries,
    updateBandwidthSettings,
    useBandwidthSettings,
} from '@/features/settings/api.ts'
import {
    MailNotSetUpFooter,
    MailNotSetUpStatus,
} from '@/features/settings/components/MailNotConfiguredAlert.tsx'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import { SwitchRow } from '@/components/ui/Forms'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const BandwidthSettingsPage = () => {
    const { t } = useLingui()
    const { data: settings, isLoading } = useBandwidthSettings()
    const mutateSettings = useQueryMutator(settingsQueries.bandwidth().queryKey)

    const form = useForm<z.input<typeof bandwidthSettingsSchema>>({
        resolver: zodResolver(bandwidthSettingsSchema),
    })

    useEffect(() => {
        if (!settings) return

        form.reset({
            overagePenaltyMode: 'custom',
            overagePenaltyAction: settings.overagePenalty.action,
            overagePenaltyRate:
                settings.overagePenalty.rate != null
                    ? String(settings.overagePenalty.rate / BYTES_PER_MB)
                    : '',
            sendUsageEmails: settings.sendUsageEmails,
        })
    }, [form, settings])

    const { mutateAsync: save } = useMutation({
        mutationFn: updateBandwidthSettings,
        onSuccess: async updated => {
            await mutateSettings(() => updated)
            toast.add({ title: t`Bandwidth settings updated`, type: 'success' })
        },
    })

    const submit = async (data: z.infer<typeof bandwidthSettingsSchema>) => {
        try {
            await save(data)
        } catch (e) {
            const handled = handleFormErrors(e, form.setError, {
                'overage_penalty': 'overagePenaltyAction',
                'overage_penalty.action': 'overagePenaltyAction',
                'overage_penalty.rate': 'overagePenaltyRate',
            })
            if (!handled) {
                toast.add({
                    title: t`Couldn't update bandwidth settings`,
                    type: 'error',
                })
            }
        }
    }

    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>
                <Trans>Bandwidth</Trans>
            </Heading>
            {isLoading || !settings ? (
                <Skeleton className={'rounded-tray h-64'} />
            ) : (
                <Form {...form} permission='settings.manage'>
                    <form
                        noValidate
                        onSubmit={form.handleSubmit(submit as any)}
                        className={'flex flex-col gap-5'}
                    >
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    <Trans>Overage penalty</Trans>
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                <PenaltyActionFields />
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    <Trans>Emails</Trans>
                                </CardTitle>
                                <CardAction>
                                    <MailNotSetUpStatus />
                                </CardAction>
                            </CardHeader>
                            <CardContent variant={'flush'}>
                                <SwitchRow
                                    name={'sendUsageEmails'}
                                    label={t`Bandwidth is running out`}
                                    description={t`Emails the owner when a server has used 80% and all of its bandwidth.`}
                                />
                            </CardContent>
                            <MailNotSetUpFooter />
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

export const Route = createLazyFileRoute('/_app/admin/settings/bandwidth')({
    component: BandwidthSettingsPage,
})
