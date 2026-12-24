import {
    type EmailInput,
    emailSchema,
    updateEmail,
} from '@/features/account/profile/api.ts'
import { currentUserQueries, useUser } from '@/features/auth/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { AuthenticatedUser } from '@/types/user.ts'
import { setFormError } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { type ReactElement, useMemo, useState } from 'react'
import { useForm } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import AuthDialog from '@/components/ui/Dialog/AuthDialog.tsx'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const defaults: EmailInput = { email: '', confirmation: '' }

interface Props {
    trigger: ReactElement
}

/**
 * A new email for the account. It changes once the link sent to the new
 * address is opened. A panel that can't send mail asks for it twice instead.
 */
const EmailChangeDialog = ({ trigger }: Props) => {
    const { t } = useLingui()
    const [open, setOpen] = useState(false)
    const { data: user } = useUser()
    const mutate = useQueryMutator<AuthenticatedUser>(currentUserQueries.all())

    const needsLink = user?.needsEmailConfirmation ?? true
    const schema = useMemo(() => emailSchema(needsLink), [needsLink])

    const form = useForm<EmailInput>({
        resolver: zodResolver(schema),
        defaultValues: defaults,
    })

    const submit = async (data: EmailInput) => {
        try {
            const updated = await updateEmail(data)

            await mutate(() => updated)
            setOpen(false)
            toast.add(
                updated.pendingEmail
                    ? {
                          title: t`Link sent`,
                          description: t`Open it to change your email. It works for 24 hours.`,
                          type: 'success',
                      }
                    : { title: t`Email changed`, type: 'success' }
            )
        } catch (e) {
            setFormError(form, e, t`Couldn't change the email`, {
                email_confirmation: 'confirmation',
            })
        }
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={next => {
                setOpen(next)
                if (next) form.reset(defaults)
            }}
        >
            <ResponsiveDialogTrigger render={trigger} />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Change email</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    {/* The dialog renders in a portal, but React still bubbles
                        its submit to the profile form around the trigger. */}
                    <form
                        noValidate
                        onSubmit={e => {
                            e.stopPropagation()
                            void form.handleSubmit(submit)(e)
                        }}
                    >
                        <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                            <InputForm
                                label={t`New email`}
                                name={'email'}
                                type={'email'}
                                autoComplete={'email'}
                                description={
                                    needsLink
                                        ? t`We send a link to this address. Your email changes once you open it.`
                                        : undefined
                                }
                            />
                            {!needsLink && (
                                <InputForm
                                    label={t`Repeat the new email`}
                                    name={'confirmation'}
                                    type={'email'}
                                    autoComplete={'off'}
                                />
                            )}
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton>
                                {needsLink ? (
                                    <Trans>Send link</Trans>
                                ) : (
                                    <Trans>Change email</Trans>
                                )}
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>

                {/* The endpoint is behind RequireIdentityConfirmation, so the
                    gate mounts inside this dialog the way the credential
                    dialogs do; Base UI nests it without a second backdrop. */}
                <AuthDialog onCancel={() => setOpen(false)} />
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default EmailChangeDialog
