import NetworkInterfaceFields from '@/features/nodes/components/Network/NetworkInterfaceFields.tsx'
import { bridgeSummary } from '@/features/nodes/components/Network/bridges.ts'
import {
    createNetworkInterface,
    forwardingValues,
    networkInterfaceQueries,
    networkInterfaceSchema,
    useNetworkInterfaces,
    useNodeBridges,
} from '@/features/nodes/network-interfaces/api.ts'
import useAfterClose from '@/hooks/use-after-close.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Route as NetworkRoute } from '@/routes/_app/admin/nodes.$nodeId/network.tsx'
import { NetworkInterface, NodeBridge } from '@/types/network-interface.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { useEffect, useId, useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldLabel,
    FieldTitle,
} from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { RadioGroup, RadioGroupItem } from '@/components/ui/RadioGroup'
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
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

/** The radio value for a bridge typed in by hand. */
const OTHER = '__other__'

const Choice = ({
    value,
    title,
    description,
}: {
    value: string
    title: string
    description?: string
}) => {
    const id = useId()

    return (
        <FieldLabel htmlFor={id}>
            <Field orientation={'horizontal'}>
                <RadioGroupItem id={id} value={value} />
                <FieldContent>
                    <FieldTitle>{title}</FieldTitle>
                    {description && (
                        <FieldDescription>{description}</FieldDescription>
                    )}
                </FieldContent>
            </Field>
        </FieldLabel>
    )
}

const emptyValues = {
    name: '',
    description: '',
    isVlanAware: false,
    vlanTag: '' as number | string | null,
    isPlacementTarget: true,
    ...forwardingValues(),
}

/**
 * Adds a bridge the node already has. The name and VLAN mode come from the
 * node, so they can't be typed wrong. "Other bridge" is for one Proxmox
 * doesn't list, such as a bridge defined in a file `/etc/network/interfaces`
 * sources.
 */
const CreateNetworkModal = () => {
    const { t } = useLingui()
    const { nodeId } = NetworkRoute.useParams()
    const id = Number(nodeId)
    const mutate = useQueryMutator<NetworkInterface[]>(
        networkInterfaceQueries.all(id)
    )
    const [open, setOpen] = useState(false)
    const [picked, setPicked] = useState<string | null>(null)

    const { data: registered } = useNetworkInterfaces(id)
    const { data: reported, isLoading, isError } = useNodeBridges(id, open)

    const candidates = (reported ?? []).filter(
        bridge => !registered?.some(existing => existing.name === bridge.name)
    )
    const bridge: NodeBridge | undefined = candidates.find(
        candidate => candidate.name === picked
    )

    const form = useForm({
        resolver: zodResolver(networkInterfaceSchema),
        defaultValues: emptyValues,
    })
    const isVlanAware = form.watch('isVlanAware')

    useEffect(() => {
        if (!isVlanAware) {
            form.setValue('vlanTag', '')
        }
    }, [form, isVlanAware])

    // With nothing to pick from, typing the name is the only way forward.
    useEffect(() => {
        if (open && (isError || (reported && candidates.length === 0))) {
            setPicked(current => current ?? OTHER)
        }
    }, [open, isError, reported, candidates.length])

    const pick = (value: string) => {
        setPicked(value)

        const chosen = candidates.find(candidate => candidate.name === value)

        form.reset(
            chosen
                ? {
                      ...emptyValues,
                      name: chosen.name,
                      description: chosen.comment ?? '',
                      isVlanAware: chosen.isVlanAware,
                  }
                : emptyValues
        )
    }

    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const changeOpen = (next: boolean) => {
        if (!next) {
            afterClose(() => {
                form.reset(emptyValues)
                setPicked(null)
            })
        }

        setOpen(next)
    }

    const submit = async (data: z.infer<typeof networkInterfaceSchema>) => {
        try {
            // Proxmox sets the VLAN mode of a bridge it lists.
            const networkInterface = await createNetworkInterface(
                id,
                bridge ? { ...data, isVlanAware: undefined } : data
            )

            await mutate(data => {
                if (!data) return

                return data.concat(networkInterface)
            }, false)

            changeOpen(false)
            toast.add({ title: t`Network interface added`, type: 'success' })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: t`Couldn’t add the network interface.`,
                    type: 'error',
                })
            }
        }
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={changeOpen}
            onOpenChangeComplete={onOpenChangeComplete}
        >
            <ResponsiveDialogTrigger
                render={
                    <Button>
                        <IconPlus className={'size-4'} />{' '}
                        <Trans>Add network interface</Trans>
                    </Button>
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Add network interface</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit as any)}>
                        <ResponsiveDialogBody className={'space-y-4'}>
                            {isError && (
                                <Alert variant={'warning'}>
                                    <AlertDescription>
                                        <Trans>
                                            Couldn’t reach this node to list its
                                            bridges. Enter the bridge name.
                                        </Trans>
                                    </AlertDescription>
                                </Alert>
                            )}

                            {isLoading ? (
                                <div className={'flex flex-col gap-2'}>
                                    {Array.from({ length: 2 }, (_, index) => (
                                        <Skeleton
                                            key={index}
                                            className={'h-14'}
                                        />
                                    ))}
                                </div>
                            ) : (
                                !isError && (
                                    <RadioGroup
                                        className={'gap-2'}
                                        value={picked ?? ''}
                                        onValueChange={value =>
                                            pick(value as string)
                                        }
                                    >
                                        {candidates.map(candidate => (
                                            <Choice
                                                key={candidate.name}
                                                value={candidate.name}
                                                title={candidate.name}
                                                description={bridgeSummary(
                                                    candidate
                                                )}
                                            />
                                        ))}
                                        <Choice
                                            value={OTHER}
                                            title={t`Other bridge`}
                                            description={
                                                candidates.length === 0
                                                    ? t`Every bridge Proxmox lists on this node is added.`
                                                    : t`A bridge Proxmox doesn’t list`
                                            }
                                        />
                                    </RadioGroup>
                                )
                            )}

                            {picked && (
                                <NetworkInterfaceFields
                                    fromNode={bridge !== undefined}
                                    allowedVlanTags={bridge?.allowedVlanTags}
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
                            <FormButton disabled={!picked}>
                                <Trans>Add network interface</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default CreateNetworkModal
