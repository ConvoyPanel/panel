import {
    PortForward,
    PortForwardSettings,
    createPortForward,
    portForwardQueries,
    portForwardSchema,
    protocolLabels,
    updatePortForward,
} from '@/features/servers/port-forwards/api.ts'
import useAfterClose from '@/hooks/use-after-close.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm, SelectForm } from '@/components/ui/Forms'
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

const protocols = Object.keys(protocolLabels) as (keyof typeof protocolLabels)[]

const emptyValues = {
    protocol: 'tcp' as const,
    publicPort: '' as number | string | null,
    privatePort: '' as number | string,
    description: '',
}

interface Props {
    uuid: string
    settings: PortForwardSettings
    open: boolean
    onOpenChange: (open: boolean) => void
    /** The forward being edited; none to add one. */
    forward?: PortForward | null
}

const PortForwardDialog = ({
    uuid,
    settings,
    open,
    onOpenChange,
    forward,
}: Props) => {
    const { t, i18n } = useLingui()
    const mutate = useQueryMutator<PortForwardSettings>(
        portForwardQueries.all(uuid)
    )
    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const form = useForm({
        resolver: zodResolver(portForwardSchema),
        defaultValues: emptyValues,
    })

    useEffect(() => {
        if (!open) return

        form.reset(
            forward
                ? {
                      protocol: forward.protocol,
                      publicPort: forward.publicPort,
                      privatePort: forward.privatePort,
                      description: forward.description ?? '',
                  }
                : emptyValues
        )
    }, [open, forward])

    const close = () => {
        afterClose(() => form.reset(emptyValues))
        onOpenChange(false)
    }

    const submit = async (data: z.infer<typeof portForwardSchema>) => {
        try {
            const saved = forward
                ? await updatePortForward(uuid, forward.id, data)
                : await createPortForward(uuid, data)

            await mutate(
                current =>
                    current && {
                        ...current,
                        forwards: [
                            ...current.forwards.filter(
                                item => item.id !== saved.id
                            ),
                            saved,
                        ].sort((a, b) => a.publicPort - b.publicPort),
                    },
                false
            )

            close()
            toast.add({
                title: forward ? t`Port forward saved` : t`Port forward added`,
                type: 'success',
            })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: forward
                        ? t`Couldn’t save the port forward.`
                        : t`Couldn’t add the port forward.`,
                    type: 'error',
                })
            }
        }
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={next => (next ? onOpenChange(true) : close())}
            onOpenChangeComplete={onOpenChangeComplete}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        {forward ? t`Edit port forward` : t`Add port forward`}
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit as any)}>
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <SelectForm
                                    name={'protocol'}
                                    label={t`Protocol`}
                                    items={protocols.map(value => ({
                                        value,
                                        label: i18n._(protocolLabels[value]),
                                    }))}
                                />
                                <div
                                    className={
                                        'grid grid-cols-2 items-start gap-4'
                                    }
                                >
                                    <InputForm
                                        name={'publicPort'}
                                        label={t`Public port`}
                                        type={'number'}
                                        min={settings.rangeStart ?? 1}
                                        max={settings.rangeEnd ?? 65535}
                                        placeholder={
                                            forward ? undefined : t`Next free`
                                        }
                                        description={
                                            settings.rangeStart !== null
                                                ? `${settings.rangeStart}–${settings.rangeEnd}`
                                                : undefined
                                        }
                                    />
                                    <InputForm
                                        name={'privatePort'}
                                        label={t`Server port`}
                                        type={'number'}
                                        min={1}
                                        max={65535}
                                        placeholder={'22'}
                                    />
                                </div>
                                <InputForm
                                    name={'description'}
                                    label={t`Description`}
                                    autoComplete={'off'}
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
                                {forward ? t`Save` : t`Add port forward`}
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default PortForwardDialog
