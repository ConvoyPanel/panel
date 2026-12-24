import {
    createRelay,
    createRelayEnrollment,
    relayQueries,
    updateRelay,
    useRelays,
} from '@/features/anchors/api.ts'
import EnrollmentPanel from '@/features/anchors/components/EnrollmentPanel.tsx'
import InstallAnchorCard from '@/features/anchors/components/InstallAnchorCard.tsx'
import { type Relay, relaySchema } from '@/features/anchors/types.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import type { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'

import { Button } from '@/components/ui/Button'
import { Card } from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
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

/**
 * `new` and `edit` open the form. `install` shows the install command for a
 * relay that already exists; adding a relay goes straight on to it.
 */
export type RelayDialogTarget =
    | { mode: 'new' }
    | { mode: 'edit'; relay: Relay }
    | { mode: 'install'; relayId: number }

interface Props {
    target: RelayDialogTarget | null
    setTarget: (target: RelayDialogTarget | null) => void
}

type RelayInput = z.input<typeof relaySchema>

const refreshRelays = () =>
    queryClient.invalidateQueries({ queryKey: relayQueries.all() })

const RelayForm = ({
    relay,
    onSaved,
}: {
    relay: Relay | null
    onSaved: (relay: Relay) => void
}) => {
    const { t } = useLingui()
    const form = useForm<RelayInput>({
        resolver: zodResolver(relaySchema),
        values: {
            name: relay?.name ?? '',
            publicUrl: relay?.publicUrl ?? '',
            panelUrlOverride: relay?.panelUrlOverride ?? '',
        },
    })

    const submit = async (data: RelayInput) => {
        try {
            const saved = relay
                ? await updateRelay(relay.id, relaySchema.parse(data))
                : await createRelay(relaySchema.parse(data))

            await refreshRelays()
            onSaved(saved)
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({ title: t`Couldn't save the relay`, type: 'error' })
            }
        }
    }

    return (
        <Form {...form}>
            <form onSubmit={form.handleSubmit(submit)}>
                <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                    <InputForm
                        name={'name'}
                        label={t`Name`}
                        autoComplete={'off'}
                    />
                    {/* The bundled relay runs beside the panel, so both of
                        its addresses follow the panel's own. */}
                    <InputForm
                        name={'publicUrl'}
                        label={t`Public URL`}
                        placeholder={'https://relay.example.com:2115'}
                        description={
                            relay?.bundled
                                ? t`Follows the panel’s address.`
                                : t`Where browsers reach this relay.`
                        }
                        autoComplete={'off'}
                        disabled={relay?.bundled}
                    />
                    {!relay?.bundled && (
                        <InputForm
                            name={'panelUrlOverride'}
                            label={t`Panel URL`}
                            placeholder={t`Same as the panel setting`}
                            description={t`Only needed when the relay reaches the panel at a different address.`}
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
                    <FormButton>{relay ? t`Save` : t`Add relay`}</FormButton>
                </ResponsiveDialogFooter>
            </form>
        </Form>
    )
}

const RelayInstall = ({ relayId }: { relayId: number }) => {
    // Issued once per open, when the panel below mounts.
    const [issuedAt] = useState(() => new Date().toISOString())
    const { data } = useRelays({ perPage: 100 })
    const relay = data?.items.find(item => item.id === relayId)
    const enrolled =
        relay?.enrolledAt !== null &&
        relay?.enrolledAt !== undefined &&
        relay.enrolledAt > issuedAt

    return (
        <>
            <InstallAnchorCard />
            {/* The panel is a tray's body: the command in the card, its
                countdown in the footer. */}
            <Card>
                <EnrollmentPanel
                    subject={`${relayId}:${issuedAt}`}
                    done={enrolled}
                    version={relay?.version}
                    issueToken={() => createRelayEnrollment(relayId)}
                    refresh={refreshRelays}
                />
            </Card>
            <ResponsiveDialogFooter className={'mt-2'}>
                {/* Close is a dialog's quiet way out; Done, once the relay
                    has enrolled, is the one thing left to do. */}
                <ResponsiveDialogClose
                    render={
                        <Button
                            variant={enrolled ? 'default' : 'ghost'}
                            type={'button'}
                        >
                            {enrolled ? (
                                <Trans>Done</Trans>
                            ) : (
                                <Trans>Close</Trans>
                            )}
                        </Button>
                    }
                />
            </ResponsiveDialogFooter>
        </>
    )
}

const RelayDialog = ({ target, setTarget }: Props) => {
    const editing = target?.mode === 'edit' ? target.relay : null
    const name = editing?.name

    return (
        <ResponsiveDialog
            open={target !== null}
            onOpenChange={open => !open && setTarget(null)}
        >
            <ResponsiveDialogContent className={'sm:max-w-xl'}>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        {target?.mode === 'install' ? (
                            <Trans>Install relay</Trans>
                        ) : editing ? (
                            <Trans>
                                Edit <bdi>{name}</bdi>
                            </Trans>
                        ) : (
                            <Trans>Add relay</Trans>
                        )}
                    </ResponsiveDialogTitle>
                    {target?.mode === 'install' && (
                        <ResponsiveDialogDescription>
                            <Trans>
                                Run both as root on the relay host.
                            </Trans>
                        </ResponsiveDialogDescription>
                    )}
                </ResponsiveDialogHeader>

                {target?.mode === 'install' ? (
                    <RelayInstall relayId={target.relayId} />
                ) : (
                    target && (
                        <RelayForm
                            relay={editing}
                            onSaved={relay =>
                                editing
                                    ? setTarget(null)
                                    : setTarget({
                                          mode: 'install',
                                          relayId: relay.id,
                                      })
                            }
                        />
                    )
                )}
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default RelayDialog
