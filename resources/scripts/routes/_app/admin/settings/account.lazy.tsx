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

const AccountSettingsPage = () => {
    const { t } = useLingui()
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
            toast.add({ title: t`Account settings updated`, type: 'success' })
        },
    })

    const submit = async (data: z.infer<typeof accountSettingsSchema>) => {
        try {
            await save(data)
        } catch {
            // Switches don't show a field error, so this toast is the only message.
            toast.add({
                title: t`Couldn't update account settings`,
                type: 'error',
            })
        }
    }

    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>
                <Trans>Accounts</Trans>
            </Heading>
            {isLoading ? (
                <Skeleton className={'rounded-tray h-64'} />
            ) : (
                <Form {...form} permission='settings.manage'>
                    {/* One form across both trays: a single save, on the page
                        under them (Settings board). */}
                    <form
                        noValidate
                        onSubmit={form.handleSubmit(submit)}
                        className={'flex flex-col gap-5'}
                    >
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    <Trans>What users can change</Trans>
                                </CardTitle>
                            </CardHeader>
                            {/* Each row says what turning it off costs, which
                                is the question the switch raises. */}
                            <CardContent variant={'flush'}>
                                <SwitchRow
                                    name={'allowNameChange'}
                                    label={t`Display name`}
                                    description={t`Shown on their account and beside their actions in the audit log.`}
                                />
                                <SwitchRow
                                    name={'allowEmailChange'}
                                    label={t`Email address`}
                                    description={t`The address they sign in with. Changing it always requires confirming their identity first.`}
                                />
                                <SwitchRow
                                    name={'allowAvatarChange'}
                                    label={t`Profile picture`}
                                    description={t`Shown beside their name. Turning this off also stops them removing one they already have.`}
                                />
                                <SwitchRow
                                    name={'allowPasswordChange'}
                                    label={t`Password`}
                                    description={t`Users who can't change their password can't reset it either.`}
                                />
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
                                    name={'allowPasswordReset'}
                                    label={t`Password reset`}
                                    description={t`Adds “Forgot password?” to the sign-in page, which emails the user a link to choose a new password.`}
                                />
                                <SwitchRow
                                    name={'sendServerReadyEmail'}
                                    label={t`Server ready`}
                                    description={t`Emails the owner when a new server finishes installing.`}
                                />
                            </CardContent>
                            <MailNotSetUpFooter />
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    <Trans>Activity log</Trans>
                                </CardTitle>
                            </CardHeader>
                            <CardContent variant={'flush'}>
                                <SwitchRow
                                    name={'revealStaffIdentity'}
                                    label={t`Name staff`}
                                    description={t`Users see which admin acted on their server. Off, they see Staff.`}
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

export const Route = createLazyFileRoute('/_app/admin/settings/account')({
    component: AccountSettingsPage,
})
