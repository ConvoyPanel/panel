import {
    type SSHKeyCreateInput,
    createSSHKey,
    sshKeyCreateSchema,
    sshKeyQueries,
} from '@/features/account/ssh-keys/api.ts'
import { SSHKey } from '@/features/account/types.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import AuthDialog from '@/components/ui/Dialog/AuthDialog.tsx'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm, TextareaForm } from '@/components/ui/Forms'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const defaultValues: SSHKeyCreateInput = { name: '', publicKey: '' }

interface Props {
    open: boolean
    onOpenChange: (open: boolean) => void
}

const SSHKeyCreateDialog = ({ open, onOpenChange }: Props) => {
    const { t } = useLingui()
    const mutate = useQueryMutator<SSHKey[]>(sshKeyQueries.all())

    const form = useForm<SSHKeyCreateInput>({
        resolver: zodResolver(sshKeyCreateSchema),
        defaultValues,
    })

    const { mutateAsync: trigger } = useMutation({
        mutationFn: createSSHKey,
        onSuccess: async key => {
            await mutate(keys => (keys ? [key, ...keys] : keys), false)
            toast.add({ title: t`SSH key added`, type: 'success' })
            onOpenChange(false)
        },
        onError: e => {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({ title: t`Couldn't add the key`, type: 'error' })
            }
        },
    })

    const close = (next: boolean) => {
        if (next) return
        onOpenChange(false)
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={close}
            onOpenChangeComplete={open => !open && form.reset(defaultValues)}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Add SSH key</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>

                <Form {...form}>
                    <form
                        onSubmit={form.handleSubmit(data =>
                            // onError has shown the failure.
                            trigger(data).catch(() => {})
                        )}
                    >
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <InputForm
                                    name={'name'}
                                    label={t`Name`}
                                    placeholder={t`Work laptop`}
                                />
                                <TextareaForm
                                    name={'publicKey'}
                                    label={t`Public key`}
                                    placeholder={t`ssh-ed25519 AAAA… user@host`}
                                />
                            </FieldGroup>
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
                                <Trans>Add SSH key</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
                {/* Adding a key now needs a confirmed identity server-side: an
                    SSH key grants server access and outlives this session, so a
                    live cookie alone must not be enough. Nested inside the
                    content so Base UI gives it no backdrop of its own. */}
                <AuthDialog onCancel={() => close(false)} />
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default SSHKeyCreateDialog
