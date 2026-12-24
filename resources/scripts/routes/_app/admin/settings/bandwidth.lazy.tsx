import PenaltyActionFields from '@/features/bandwidth/components/PenaltyActionFields.tsx'
import { BYTES_PER_MB } from '@/features/bandwidth/overage-penalty.ts'
import {
    bandwidthSettingsSchema,
    settingsQueries,
    updateBandwidthSettings,
    useBandwidthSettings,
} from '@/features/settings/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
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
                <Form {...form}>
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
