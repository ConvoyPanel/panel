import { shareServer, subuserQueries } from '@/features/subusers/api.ts'
import PermissionPicker from '@/features/subusers/components/PermissionPicker.tsx'
import {
    type ShareServerInput,
    shareServerSchema,
} from '@/features/subusers/types.ts'
import type { UserInvite } from '@/features/users/api.ts'
import { handleFormErrors, hasFieldErrorsOutside } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconMailForward, IconPlus } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { format } from 'date-fns'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { queryClient } from '@/lib/query-client.ts'

import { Button } from '@/components/ui/Button'
import CopyValue from '@/components/ui/CopyValue.tsx'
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

interface Props {
    server: string
}

const defaultValues: ShareServerInput = { email: '', permissions: [] }

const ShareServerDialog = ({ server }: Props) => {
    const { t } = useLingui()
    const [open, setOpen] = useState(false)
    const [invite, setInvite] = useState<UserInvite | null>(null)

    const form = useForm<ShareServerInput>({
        resolver: zodResolver(shareServerSchema),
        defaultValues,
    })

    const { mutateAsync: submit } = useMutation({
        mutationFn: (data: ShareServerInput) => shareServer(server, data),
    })

    const expiresOn = invite && format(new Date(invite.expiresAt), 'PP')

    const close = () => setOpen(false)

    const onOpenChangeComplete = (next: boolean) => {
        if (next) return

        setInvite(null)
        form.reset(defaultValues)
    }

    const onSubmit = async (data: ShareServerInput) => {
        try {
            const result = await submit(data)

            await queryClient.invalidateQueries({
                queryKey: subuserQueries.all(server),
            })

            // An invited account leaves the dialog open on the link. Closing straight into a
            // toast would throw away the one thing there is to pass on.
            if (result.invite) {
                setInvite(result.invite)

                return
            }

            toast.add({ title: t`Server shared`, type: 'success' })
            close()
        } catch (error) {
            // The permission picker has no field error.
            if (
                !handleFormErrors(error, form.setError) ||
                hasFieldErrorsOutside(error, ['email'])
            ) {
                toast.add({
                    title: t`Couldn't share the server`,
                    type: 'error',
                })
            }
        }
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={next => (next ? setOpen(true) : close())}
            onOpenChangeComplete={onOpenChangeComplete}
        >
            <ResponsiveDialogTrigger
                render={
                    <Button>
                        <IconPlus className={'size-4'} />{' '}
                        <Trans>Share server</Trans>
                    </Button>
                }
            />
            <ResponsiveDialogContent className={'@container sm:max-w-2xl'}>
                {invite ? (
                    <>
                        <ResponsiveDialogHeader>
                            <ResponsiveDialogTitle>
                                <Trans>Invitation sent</Trans>
                            </ResponsiveDialogTitle>
                        </ResponsiveDialogHeader>
                        <ResponsiveDialogBody className={'flex flex-col gap-3'}>
                            <p className={'text-muted-foreground text-sm'}>
                                {invite.emailed
                                    ? t`The link is below as well.`
                                    : t`Mail is not set up. Send this link yourself.`}
                            </p>
                            <div
                                className={
                                    'bg-muted/50 flex items-start gap-2 rounded-lg border p-3'
                                }
                            >
                                <IconMailForward
                                    className={
                                        'text-muted-foreground mt-0.5 size-4 shrink-0'
                                    }
                                />
                                <CopyValue
                                    label={t`invitation link`}
                                    value={invite.link}
                                    className={'text-xs break-all'}
                                />
                            </div>
                            <p className={'text-muted-foreground text-sm'}>
                                <Trans>Single use. Expires {expiresOn}.</Trans>
                            </p>
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <Button onClick={close}>
                                <Trans>Done</Trans>
                            </Button>
                        </ResponsiveDialogFooter>
                    </>
                ) : (
                    <>
                        <ResponsiveDialogHeader>
                            <ResponsiveDialogTitle>
                                <Trans>Share server</Trans>
                            </ResponsiveDialogTitle>
                        </ResponsiveDialogHeader>
                        <Form {...form}>
                            <form onSubmit={form.handleSubmit(onSubmit)}>
                                <ResponsiveDialogBody
                                    className={'flex flex-col gap-5'}
                                >
                                    <InputForm
                                        name={'email'}
                                        label={t`Email`}
                                        type={'email'}
                                        autoComplete={'off'}
                                    />
                                    <PermissionPicker name={'permissions'} />
                                </ResponsiveDialogBody>
                                <ResponsiveDialogFooter className={'mt-4'}>
                                    <ResponsiveDialogClose
                                        render={
                                            <Button
                                                variant={'ghost'}
                                                type={'button'}
                                            >
                                                <Trans>Cancel</Trans>
                                            </Button>
                                        }
                                    />
                                    <FormButton>
                                        <Trans>Share</Trans>
                                    </FormButton>
                                </ResponsiveDialogFooter>
                            </form>
                        </Form>
                    </>
                )}
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default ShareServerDialog
