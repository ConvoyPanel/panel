import {
    anchorSettingsQuery,
    anchorSettingsSchema,
    updateAnchorSettings,
    useAnchorSettings,
} from '@/features/settings/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const AnchorSettingsPage = () => {
    const { data: settings, isLoading } = useAnchorSettings()
    const mutateSettings = useQueryMutator(anchorSettingsQuery().queryKey)

    const form = useForm<z.infer<typeof anchorSettingsSchema>>({
        resolver: zodResolver(anchorSettingsSchema),
        defaultValues: { panelUrl: '' },
    })

    useEffect(() => {
        if (!settings) return

        form.reset({ panelUrl: settings.panelUrl ?? '' })
    }, [form, settings])

    const { mutateAsync: save } = useMutation({
        mutationFn: updateAnchorSettings,
        onSuccess: async updated => {
            await mutateSettings(() => updated)
            toast.add({ title: 'Anchor settings updated', type: 'success' })
        },
    })

    const submit = async (data: z.infer<typeof anchorSettingsSchema>) => {
        try {
            await save(data)
        } catch (e) {
            handleFormErrors(e, form.setError)
            toast.add({
                title: "Couldn't update Anchor settings",
                type: 'error',
            })
            console.error(e)
        }
    }

    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>Anchor</Heading>
            {isLoading ? (
                <Skeleton className={'rounded-tray h-64'} />
            ) : (
                <Form {...form}>
                    <form
                        onSubmit={form.handleSubmit(submit)}
                        className={'flex flex-col gap-5'}
                    >
                        <Card>
                            <CardHeader>
                                <CardTitle>Connection</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <InputForm
                                    name={'panelUrl'}
                                    label={'Panel URL'}
                                    placeholder={'https://panel.example.com'}
                                    description={
                                        "Leave blank to use the panel's own address."
                                    }
                                />
                            </CardContent>
                        </Card>

                        <div className={'flex justify-end'}>
                            <FormButton>Save changes</FormButton>
                        </div>
                    </form>
                </Form>
            )}
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/settings/anchor')({
    component: AnchorSettingsPage,
})
