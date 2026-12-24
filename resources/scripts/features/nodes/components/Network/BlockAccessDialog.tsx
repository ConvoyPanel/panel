import {
    blockAccessSchema,
    networkInterfaceQueries,
    updateNodeAccess,
} from '@/features/nodes/network-interfaces/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { NetworkInterface, NodeDnsClient } from '@/types/network-interface.ts'
import { getApiErrorReason, setFormError } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { CheckboxForm, InputForm } from '@/components/ui/Forms'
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
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

/** Servers named in the dialog; more than that and it counts the rest. */
const MAX_NAMED = 5

/** Who would lose their DNS, and what they use now. */
const DnsClients = ({ clients }: { clients: NodeDnsClient[] }) => {
    const rest = clients.length - MAX_NAMED

    return (
        <div className={'text-foreground flex flex-col gap-1.5 text-sm'}>
            <p>
                <Plural
                    value={clients.length}
                    one={
                        '# server uses this node to look up names, and can’t once it’s blocked:'
                    }
                    other={
                        '# servers use this node to look up names, and can’t once it’s blocked:'
                    }
                />
            </p>
            <ul className={'text-muted-foreground flex flex-col gap-1'}>
                {clients.slice(0, MAX_NAMED).map(client => (
                    <li key={client.id} className={'min-w-0 break-words'}>
                        <Link
                            to={'/admin/servers/$serverId'}
                            params={{ serverId: String(client.id) }}
                            className={
                                'text-foreground underline underline-offset-2'
                            }
                        >
                            <bdi>{client.name}</bdi>
                        </Link>{' '}
                        {client.isRestartPending ? (
                            <Trans>has new nameservers, needs a restart</Trans>
                        ) : client.nameservers.length > 0 ? (
                            <span className={'tabular-nums'}>
                                {client.nameservers.join(', ')}
                            </span>
                        ) : (
                            <Trans>couldn’t be checked, so it’s counted</Trans>
                        )}
                    </li>
                ))}
                {rest > 0 && (
                    <li>
                        <Trans>and {rest} more</Trans>
                    </li>
                )}
            </ul>
        </div>
    )
}

interface Props {
    nodeId: number
    /** The bridge whose servers lose access to the node. */
    networkInterface: NetworkInterface | null | undefined
    open: boolean
    onOpenChange: (open: boolean) => void
}

/** Confirms closing the node to the servers on one of its bridges. */
const BlockAccessDialog = ({
    nodeId,
    networkInterface,
    open,
    onOpenChange,
}: Props) => {
    const { t } = useLingui()
    const mutate = useQueryMutator<NetworkInterface[]>(
        networkInterfaceQueries.all(nodeId)
    )
    const name = networkInterface?.name
    const access = networkInterface?.nodeAccess
    const canBlock = access?.canBlock ?? false

    const {
        data: clients,
        error,
        isPending,
        refetch,
    } = useQuery({
        ...networkInterfaceQueries.dnsClients(
            nodeId,
            networkInterface?.id ?? 0
        ),
        enabled: open && canBlock && !!networkInterface,
    })
    const hasClients = (clients?.length ?? 0) > 0
    const areAllChanged = clients?.every(client => client.isRestartPending)

    const form = useForm({
        resolver: zodResolver(blockAccessSchema),
        defaultValues: { allowedAddresses: '', replaceNameservers: true },
    })

    useEffect(() => {
        if (!open || !networkInterface) return

        form.reset({
            allowedAddresses:
                networkInterface.nodeAccess?.allowedAddresses.join(' ') ?? '',
            replaceNameservers: true,
        })
        // Only when it opens: the list is refetched while it is open.
    }, [open, networkInterface?.id])

    const submit = async (data: z.infer<typeof blockAccessSchema>) => {
        if (!networkInterface) return

        const isWaiting = hasClients && data.replaceNameservers

        try {
            const updated = await updateNodeAccess(
                nodeId,
                networkInterface.id,
                { ...data, replaceNameservers: isWaiting }
            )

            await mutate(
                list =>
                    list?.map(item =>
                        item.id === updated.id ? updated : item
                    ),
                false
            )
            onOpenChange(false)
            toast.add(
                isWaiting
                    ? {
                          title: t`The block is waiting`,
                          description: t`It starts once the servers that use this node to look up names have restarted.`,
                          type: 'success',
                      }
                    : {
                          title: t`Blocking access to the node`,
                          type: 'success',
                      }
            )
        } catch (e) {
            setFormError(form, e, t`Couldn’t block access to the node.`)
        }
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Block access to the node?</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        {canBlock ? (
                            <>
                                <Trans>
                                    Servers on {name} can no longer open SSH,
                                    the Proxmox login or Anchor on this node, or
                                    look up its private names.
                                </Trans>{' '}
                                {clients && !hasClients && (
                                    <Trans>
                                        Their internet access stays the same.
                                    </Trans>
                                )}
                            </>
                        ) : (
                            <Trans>
                                The version of Anchor on this node can’t do
                                that. Update Anchor, then try again.
                            </Trans>
                        )}
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form noValidate onSubmit={form.handleSubmit(submit)}>
                        {canBlock && (
                            <ResponsiveDialogBody>
                                <FieldGroup>
                                    {isPending ? (
                                        <Skeleton className={'h-16 w-full'} />
                                    ) : error ? (
                                        <Alert variant={'destructive'}>
                                            <AlertTitle>
                                                <Trans>
                                                    Couldn’t read which servers
                                                    use this node to look up
                                                    names
                                                </Trans>
                                            </AlertTitle>
                                            <AlertDescription>
                                                <p>
                                                    {getApiErrorReason(error)}
                                                </p>
                                                <Button
                                                    type={'button'}
                                                    variant={'outline'}
                                                    size={'sm'}
                                                    className={'mt-2'}
                                                    onClick={() =>
                                                        void refetch()
                                                    }
                                                >
                                                    <Trans>Try again</Trans>
                                                </Button>
                                            </AlertDescription>
                                        </Alert>
                                    ) : (
                                        hasClients && (
                                            <>
                                                <DnsClients clients={clients} />
                                                <CheckboxForm
                                                    name={'replaceNameservers'}
                                                    label={
                                                        areAllChanged
                                                            ? t`Wait for them to restart`
                                                            : t`Give them other nameservers first`
                                                    }
                                                    description={t`From their pool, the node or Settings. A server uses them after a restart in Convoy, not one from inside it, and gets new SSH host keys then. The block starts when all have restarted.`}
                                                />
                                            </>
                                        )
                                    )}
                                    <p className={'text-foreground text-sm'}>
                                        <Trans>
                                            Do you manage this node from a
                                            server on {name}? Enter that
                                            server’s address first, or you lock
                                            yourself out.
                                        </Trans>
                                    </p>
                                    <InputForm
                                        name={'allowedAddresses'}
                                        technical
                                        label={t`Address that keeps access`}
                                        placeholder={'10.21.0.15'}
                                        autoComplete={'off'}
                                        description={t`Optional. IPv4 or IPv6, several separated by spaces.`}
                                    />
                                </FieldGroup>
                            </ResponsiveDialogBody>
                        )}
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        {canBlock ? (
                                            <Trans>Cancel</Trans>
                                        ) : (
                                            <Trans>Close</Trans>
                                        )}
                                    </Button>
                                }
                            />
                            {canBlock && (
                                <FormButton disabled={!clients}>
                                    <Trans>Block access</Trans>
                                </FormButton>
                            )}
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default BlockAccessDialog
