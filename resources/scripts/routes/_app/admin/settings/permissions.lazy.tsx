import {
    permissionSettingsQuery,
    permissionSettingsSchema,
    updatePermissionSettings,
    usePermissionSettings,
} from '@/features/settings/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import { SwitchRow } from '@/components/ui/Forms'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

type Values = z.infer<typeof permissionSettingsSchema>

const PermissionSettingsPage = () => {
    const { t } = useLingui()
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
            toast.add({ title: t`Sharing settings updated`, type: 'success' })
        },
    })

    const submit = async (data: Values) => {
        try {
            await save(data)
        } catch {
            // Switches don't show a field error, so this toast is the only message.
            toast.add({
                title: t`Couldn't update sharing settings`,
                type: 'error',
            })
        }
    }

    const guests = settings?.guestAccountCount ?? 0

    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>
                <Trans>Sharing</Trans>
            </Heading>
            {isLoading ? (
                <Skeleton className={'rounded-tray h-48'} />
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
                                    <Trans>Guest accounts</Trans>
                                </CardTitle>
                            </CardHeader>
                            {/* What turning it off costs, with the real
                                number: it signs the existing guests out. */}
                            <CardContent variant={'flush'}>
                                <SwitchRow
                                    name={'allowGuestAccounts'}
                                    label={t`Share with new people`}
                                    description={
                                        guests === 0
                                            ? t`Sharing a server with an address that has no account creates a guest account. Turning this off signs out any that exist.`
                                            : t`${plural(guests, {
                                                  one: 'Sharing a server with an address that has no account creates a guest account. Turning this off signs out the existing guest account.',
                                                  other: 'Sharing a server with an address that has no account creates a guest account. Turning this off signs out the # existing guest accounts.',
                                              })}`
                                    }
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
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/settings/permissions')({
    component: PermissionSettingsPage,
})
