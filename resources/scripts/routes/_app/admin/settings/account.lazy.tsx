import {
    accountSettingsQuery,
    accountSettingsSchema,
    updateAccountSettings,
    useAccountSettings,
} from '@/features/settings/api.ts'
import {
    MailNotSetUpFooter,
    MailNotSetUpStatus,
} from '@/features/settings/components/MailNotConfiguredAlert.tsx'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { zodResolver } from '@hookform/resolvers/zod'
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

const AccountSettingsPage = () => {
    const { data: settings, isLoading } = useAccountSettings()
    const mutateSettings = useQueryMutator(accountSettingsQuery().queryKey)

    const form = useForm<z.infer<typeof accountSettingsSchema>>({
        resolver: zodResolver(accountSettingsSchema),
        defaultValues: {
            allowNameChange: true,
            allowEmailChange: true,
            allowPasswordChange: true,
            allowAvatarChange: true,
            allowPasswordReset: false,
            sendServerReadyEmail: true,
            revealStaffIdentity: false,
        },
    })

    useEffect(() => {
        if (!settings) return

        form.reset({
            allowNameChange: settings.allowNameChange,
            allowEmailChange: settings.allowEmailChange,
            allowPasswordChange: settings.allowPasswordChange,
            allowAvatarChange: settings.allowAvatarChange,
            allowPasswordReset: settings.allowPasswordReset,
            sendServerReadyEmail: settings.sendServerReadyEmail,
            revealStaffIdentity: settings.revealStaffIdentity,
        })
    }, [form, settings])

    const { mutateAsync: save } = useMutation({
        mutationFn: updateAccountSettings,
        onSuccess: async updated => {
            await mutateSettings(() => updated)
            toast.add({ title: 'Account settings updated', type: 'success' })
        },
    })

    const submit = async (data: z.infer<typeof accountSettingsSchema>) => {
        try {
            await save(data)
        } catch {
            // Switches don't show a field error, so this toast is the only message.
            toast.add({
                title: "Couldn't update account settings",
                type: 'error',
            })
        }
    }

    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>Accounts</Heading>
            {isLoading ? (
                <Skeleton className={'rounded-tray h-64'} />
            ) : (
                <Form {...form}>
                    {/* One form across both trays: a single save, on the page
                        under them (Settings board). */}
                    <form
                        onSubmit={form.handleSubmit(submit)}
                        className={'flex flex-col gap-5'}
                    >
                        <Card>
                            <CardHeader>
                                <CardTitle>What users can change</CardTitle>
                            </CardHeader>
                            {/* Each row says what turning it off costs, which
                                is the question the switch raises. */}
                            <CardContent variant={'flush'}>
                                <SwitchRow
                                    name={'allowNameChange'}
                                    label={'Display name'}
                                    description={
                                        'Shown on their account and beside their actions in the audit log.'
                                    }
                                />
                                <SwitchRow
                                    name={'allowEmailChange'}
                                    label={'Email address'}
                                    description={
                                        'The address they sign in with. Changing it always requires confirming their identity first.'
                                    }
                                />
                                <SwitchRow
                                    name={'allowAvatarChange'}
                                    label={'Profile picture'}
                                    description={
                                        'Shown beside their name. Turning this off also stops them removing one they already have.'
                                    }
                                />
                                <SwitchRow
                                    name={'allowPasswordChange'}
                                    label={'Password'}
                                    description={
                                        "Users who can't change their password can't reset it either."
                                    }
                                />
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>Emails</CardTitle>
                                <CardAction>
                                    <MailNotSetUpStatus />
                                </CardAction>
                            </CardHeader>
                            <CardContent variant={'flush'}>
                                <SwitchRow
                                    name={'allowPasswordReset'}
                                    label={'Password reset'}
                                    description={
                                        'Adds “Forgot password?” to the sign-in page, which emails the user a link to choose a new password.'
                                    }
                                />
                                <SwitchRow
                                    name={'sendServerReadyEmail'}
                                    label={'Server ready'}
                                    description={
                                        'Emails the owner when a new server finishes installing.'
                                    }
                                />
                            </CardContent>
                            <MailNotSetUpFooter />
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>Activity log</CardTitle>
                            </CardHeader>
                            <CardContent variant={'flush'}>
                                <SwitchRow
                                    name={'revealStaffIdentity'}
                                    label={'Name staff'}
                                    description={
                                        'Users see which admin acted on their server. Off, they see Staff.'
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

export const Route = createLazyFileRoute('/_app/admin/settings/account')({
    component: AccountSettingsPage,
})
