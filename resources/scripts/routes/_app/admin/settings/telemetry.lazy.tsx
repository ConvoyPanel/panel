import {
    telemetrySettingsQuery,
    telemetrySettingsSchema,
    updateTelemetrySettings,
    useTelemetrySettings,
} from '@/features/settings/api.ts'
import TelemetryReportDialog from '@/features/settings/components/TelemetryReportDialog.tsx'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useEffect, useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import { SwitchRow } from '@/components/ui/Forms'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const TelemetrySettingsPage = () => {
    const { t } = useLingui()
    const { data: settings, isLoading } = useTelemetrySettings()
    const mutateSettings = useQueryMutator(telemetrySettingsQuery().queryKey)
    const [reportOpen, setReportOpen] = useState(false)

    const form = useForm<z.infer<typeof telemetrySettingsSchema>>({
        resolver: zodResolver(telemetrySettingsSchema),
        defaultValues: { enabled: true },
    })

    useEffect(() => {
        if (!settings) return

        form.reset({ enabled: settings.enabled })
    }, [form, settings])

    const { mutateAsync: save } = useMutation({
        mutationFn: updateTelemetrySettings,
        onSuccess: async updated => {
            await mutateSettings(() => updated)
            toast.add({ title: t`Telemetry settings updated`, type: 'success' })
        },
    })

    const submit = async (data: z.infer<typeof telemetrySettingsSchema>) => {
        try {
            await save(data)
        } catch {
            // Switches don't show a field error, so this toast is the only message.
            toast.add({
                title: t`Couldn't update telemetry settings`,
                type: 'error',
            })
        }
    }

    const disabledBy = settings?.disabledBy ?? null

    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>
                <Trans>Telemetry</Trans>
            </Heading>
            {isLoading ? (
                <Skeleton className={'rounded-tray h-40'} />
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
                                    <Trans>Usage report</Trans>
                                </CardTitle>
                            </CardHeader>
                            <CardContent variant={'flush'}>
                                <SwitchRow
                                    name={'enabled'}
                                    label={t`Send a daily report`}
                                    description={
                                        disabledBy
                                            ? t`Turned off by ${disabledBy}.`
                                            : t`Counts of accounts, nodes, servers and page views, which features are on, and version numbers. No names, addresses or license key. Turning it off deletes the reports already sent.`
                                    }
                                    disabled={disabledBy !== null}
                                />
                            </CardContent>
                            <CardFooter>
                                <Button
                                    type={'button'}
                                    variant={'outline'}
                                    onClick={() => setReportOpen(true)}
                                >
                                    <Trans>View report</Trans>
                                </Button>
                            </CardFooter>
                        </Card>

                        <div className={'flex justify-end'}>
                            <FormButton
                                disabled={
                                    disabledBy !== null ||
                                    !form.formState.isDirty
                                }
                            >
                                <Trans>Save changes</Trans>
                            </FormButton>
                        </div>
                    </form>
                </Form>
            )}
            <TelemetryReportDialog
                open={reportOpen}
                onOpenChange={setReportOpen}
            />
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/settings/telemetry')({
    component: TelemetrySettingsPage,
})
