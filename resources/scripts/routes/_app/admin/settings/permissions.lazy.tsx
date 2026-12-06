import {
    permissionSettingsQuery,
    permissionSettingsSchema,
    updatePermissionSettings,
    usePermissionSettings,
} from '@/features/settings/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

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

type Values = z.infer<typeof permissionSettingsSchema>

const PermissionSettingsPage = () => {
    const { data: settings, isLoading } = usePermissionSettings()
    const mutateSettings = useQueryMutator(permissionSettingsQuery().queryKey)

    const form = useForm<Values>({
        resolver: zodResolver(permissionSettingsSchema),
        defaultValues: { allowGuestAccounts: false },
    })

    useEffect(() => {
        if (!settings) return

        form.reset({ allowGuestAccounts: settings.allowGuestAccounts })
    }, [form, settings])

    const { mutateAsync: save } = useMutation({
        mutationFn: updatePermissionSettings,
        onSuccess: async updated => {
            await mutateSettings(() => updated)
            toast.add({ title: 'Sharing settings updated', type: 'success' })
        },
    })

    const submit = async (data: Values) => {
        try {
            await save(data)
        } catch (e) {
            handleFormErrors(e, form.setError)
            toast.add({
                title: "Couldn't update sharing settings",
                type: 'error',
            })
            console.error(e)
        }
    }

    const guests = settings?.guestAccountCount ?? 0

    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>Sharing</Heading>
            {isLoading ? (
                <Skeleton className={'rounded-tray h-48'} />
            ) : (
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <Card>
                            <CardHeader>
                                <CardTitle>Guest accounts</CardTitle>
                            </CardHeader>
                            {/* What turning it off costs, with the real
                                number: it signs the existing guests out. */}
                            <CardContent variant={'flush'}>
                                <SwitchRow
                                    name={'allowGuestAccounts'}
                                    label={'Share with new people'}
                                    description={
                                        `Sharing a server with an address that has no account creates a guest account. ${
                                            guests === 0
                                                ? 'Turning this off signs out any that exist.'
                                                : guests === 1
                                                  ? 'Turning this off signs out the existing guest account.'
                                                  : `Turning this off signs out the ${guests} existing guest accounts.`
                                        }`
                                    }
                                />
                            </CardContent>
                            <CardFooter>
                                <FormButton>Save changes</FormButton>
                            </CardFooter>
                        </Card>
                    </form>
                </Form>
            )}
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/settings/permissions')({
    component: PermissionSettingsPage,
})
