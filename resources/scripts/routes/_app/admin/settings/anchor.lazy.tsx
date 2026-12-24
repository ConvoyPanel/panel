import { useRelays } from '@/features/anchors/api.ts'
import EnrollmentKeysCard from '@/features/anchors/components/EnrollmentKeysCard.tsx'
import PanelKeyCard from '@/features/anchors/components/PanelKeyCard.tsx'
import {
    anchorSettingsQuery,
    anchorSettingsSchema,
    updateAnchorSettings,
    useAnchorSettings,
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
import { InputForm, SelectForm } from '@/components/ui/Forms'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const AnchorSettingsPage = () => {
    const { t } = useLingui()
    const { data: settings, isLoading } = useAnchorSettings()
    const { data: relays } = useRelays({ perPage: 100 })
    const mutateSettings = useQueryMutator(anchorSettingsQuery().queryKey)

    const form = useForm<z.infer<typeof anchorSettingsSchema>>({
        resolver: zodResolver(anchorSettingsSchema),
        defaultValues: { panelUrl: '', defaultRelayId: 'none' },
    })

    useEffect(() => {
        if (!settings) return

        form.reset({
            panelUrl: settings.panelUrl ?? '',
            defaultRelayId:
                settings.defaultRelayId === null
                    ? 'none'
                    : String(settings.defaultRelayId),
        })
    }, [form, settings])

    const { mutateAsync: save } = useMutation({
        mutationFn: updateAnchorSettings,
        onSuccess: async updated => {
            await mutateSettings(() => updated)
            toast.add({ title: t`Anchor settings updated`, type: 'success' })
        },
    })

    const submit = async (data: z.infer<typeof anchorSettingsSchema>) => {
        try {
            await save(data)
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: t`Couldn't update Anchor settings`,
                    type: 'error',
                })
            }
        }
    }

    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>
                <Trans>Anchor</Trans>
            </Heading>
            {isLoading ? (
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
                                    <Trans>Connection</Trans>
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                <InputForm
                                    name={'panelUrl'}
                                    technical
                                    label={t`Panel URL`}
                                    placeholder={'https://panel.example.com'}
                                    description={t`Leave blank to use the panel's own address.`}
                                />
                            </CardContent>
                            <CardContent>
                                <SelectForm
                                    name={'defaultRelayId'}
                                    label={t`Default relay`}
                                    description={t`Consoles for nodes without a relay of their own go through this one.`}
                                    items={[
                                        {
                                            value: 'none',
                                            label: t`None (browsers connect to the agent)`,
                                        },
                                        ...(relays?.items ?? []).map(relay => ({
                                            value: String(relay.id),
                                            label: relay.name,
                                        })),
                                    ]}
                                />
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
            <PanelKeyCard />
            <EnrollmentKeysCard />
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/settings/anchor')({
    component: AnchorSettingsPage,
})
