import {
    allowedNetworksSchema,
    updateTokenNetworks,
} from '@/features/tokens/api.ts'
import { type ApiKey, type PaginatedApiKeys } from '@/features/tokens/types.ts'
import type { Mutator } from '@/types/query.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import AuthDialog from '@/components/ui/Dialog/AuthDialog.tsx'
import { Form, FormButton } from '@/components/ui/Form'
import { TextareaForm } from '@/components/ui/Forms'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

const schema = z.object({ allowedNetworks: allowedNetworksSchema })
type Input = z.infer<typeof schema>

interface Props {
    token: ApiKey | null
    onClose: () => void
    mutate: Mutator<PaginatedApiKeys>
}

const EditTokenNetworksModal = ({ token, onClose, mutate }: Props) => {
    const { t } = useLingui()
    const form = useForm<Input>({
        resolver: zodResolver(schema),
        defaultValues: { allowedNetworks: '' },
    })

    useEffect(() => {
        if (!token) return

        form.reset({ allowedNetworks: token.allowedNetworks.join('\n') })
    }, [form, token])

    const submit = async ({ allowedNetworks }: Input) => {
        if (!token) return

        try {
            const updated = await updateTokenNetworks(token.id, allowedNetworks)

            await mutate(data =>
                data
                    ? {
                          ...data,
                          items: data.items.map(item =>
                              item.id === updated.id ? updated : item
                          ),
                      }
                    : data
            )

            onClose()
            toast.add({
                title: t`Network access updated`,
                type: 'success',
            })
        } catch (error) {
            if (
                !handleFormErrors(error, form.setError, {
                    allowed_networks: 'allowedNetworks',
                })
            ) {
                toast.add({
                    title: t`Couldn't update network access`,
                    type: 'error',
                })
            }
        }
    }

    return (
        <ResponsiveDialog
            open={token !== null}
            onOpenChange={open => !open && onClose()}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Edit network access</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        {token?.name}
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form
                        onSubmit={form.handleSubmit(submit)}
                        className={'contents'}
                    >
                        <ResponsiveDialogBody>
                            <TextareaForm
                                name={'allowedNetworks'}
                                label={t`Allowed addresses and ranges`}
                                placeholder={'203.0.113.10\n2001:db8::/48'}
                                rows={7}
                                description={t`One IPv4 or IPv6 address or CIDR range per line. Leave empty to allow any address.`}
                            />
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton>
                                <Trans>Save changes</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
                <AuthDialog onCancel={onClose} />
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default EditTokenNetworksModal
