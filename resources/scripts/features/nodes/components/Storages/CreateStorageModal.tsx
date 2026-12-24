import {
    createStorage,
    getStoragesProxmox,
    registerStorageSchema,
    storageQueries,
    useStorages,
} from '@/features/nodes/storages/api.ts'
import { NodeStorage, StorageProxmox } from '@/features/nodes/types.ts'
import useAfterClose from '@/hooks/use-after-close.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Route as StorageRoute } from '@/routes/_app/admin/nodes.$nodeId/storages.tsx'
import { handleFormErrors, hasFieldErrorsOutside } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconDatabase, IconPlugConnectedX, IconPlus } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import byteSize from 'byte-size'
import { useId, useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import { CardContent } from '@/components/ui/Card'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldGroup,
    FieldLabel,
    FieldTitle,
} from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm, LimitField } from '@/components/ui/Forms'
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

const fmt = (bytes: number) => {
    const { value, unit } = byteSize(bytes, { units: 'iec', precision: 2 })

    return `${value} ${unit}`
}

/** What Proxmox says this storage may hold, in the panel's own words. */
const contentSummary = (storage: StorageProxmox) =>
    [
        storage.storesKvm && 'KVM',
        storage.storesLxc && 'LXC',
        storage.storesLxcTemplates && t`LXC templates`,
        storage.storesBackups && t`Backups`,
        storage.storesIso && 'ISO',
        storage.storesSnippets && t`Snippets`,
    ]
        .filter(Boolean)
        .join(' · ')

const StorageChoice = ({ storage }: { storage: StorageProxmox }) => {
    const id = useId()

    return (
        <FieldLabel htmlFor={id}>
            <Field orientation={'horizontal'}>
                <RadioGroupItem id={id} value={storage.name} />
                <FieldContent>
                    <FieldTitle>{storage.name}</FieldTitle>
                    <FieldDescription>
                        {fmt(storage.total)}
                        {contentSummary(storage) &&
                            ` · ${contentSummary(storage)}`}
                    </FieldDescription>
                </FieldContent>
            </Field>
        </FieldLabel>
    )
}

/**
 * Registers a storage Proxmox already has.
 *
 * Used to be a form asking for the name, size and content types by hand -- all
 * of which the host already knows, and any of which could be typed wrong and
 * then silently disagree with it forever. Those now come from the picked
 * storage, and the operator supplies only what Proxmox cannot know: what to call
 * it, and how much headroom Convoy should never allocate into.
 */
const CreateStorageModal = () => {
    const { nodeId } = StorageRoute.useParams()
    const id = Number(nodeId)
    const mutate = useQueryMutator<NodeStorage[]>(storageQueries.all(id))
    const [open, setOpen] = useState(false)
    const [picked, setPicked] = useState<string | null>(null)

    const { data: registered } = useStorages(id)

    const {
        data: reported,
        isLoading,
        isError,
    } = useQuery({
        queryKey: [...storageQueries.all(id), 'proxmox'] as const,
        queryFn: () => getStoragesProxmox(id),
        // Costs a live Proxmox call, so it waits until the dialog is opened.
        enabled: open,
        // An unreachable node is a settled answer, not a blip -- the same reason
        // nodeQueries.status does this. Retrying holds the dialog on skeletons
        // for the better part of a minute before showing the same result.
        retry: false,
    })

    // Anything already registered here is not a candidate; registering it twice
    // is the one thing the node's uniqueness rule would reject anyway.
    const candidates = (reported ?? []).filter(
        storage => !registered?.some(existing => existing.name === storage.name)
    )

    const isBackupServer =
        candidates.find(candidate => candidate.name === picked)?.type === 'pbs'

    const form = useForm({
        resolver: zodResolver(registerStorageSchema),
        defaultValues: {
            displayName: '',
            description: '',
            // Off: no headroom (LimitField's off value).
            reservedBytes: null as number | string | null,
        },
    })

    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const submit = async ({
        reservedBytes,
        ...data
    }: z.infer<typeof registerStorageSchema>) => {
        const storage = candidates.find(candidate => candidate.name === picked)

        if (!storage) return

        try {
            const created = await createStorage(id, {
                ...data,
                name: storage.name,
                // Straight from the host, so the figure Convoy stores and the
                // one Proxmox reports cannot drift apart.
                size: storage.total,
                reservedBytes: reservedBytes
                    ? Math.round(reservedBytes * 1024 ** 3)
                    : null,
                // Content types are not sent: the panel reads them off the node
                // by name, so the browser cannot hand it a different answer than
                // the one it just displayed.
            })

            await mutate(existing => existing?.concat(created), false)

            afterClose(() => {
                form.reset()
                setPicked(null)
            })
            setOpen(false)
            toast.add({ title: t`Storage added`, type: 'success' })
        } catch (e) {
            // The picked storage's name and size aren't fields.
            if (
                !handleFormErrors(e, form.setError) ||
                hasFieldErrorsOutside(e, [
                    'display_name',
                    'description',
                    'reserved_bytes',
                ])
            ) {
                toast.add({
                    title: t`Couldn’t add the storage.`,
                    type: 'error',
                })
            }
        }
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={setOpen}
            onOpenChangeComplete={onOpenChangeComplete}
        >
            <ResponsiveDialogTrigger
                render={
                    <Button>
                        <IconPlus className={'size-4'} />{' '}
                        <Trans>Add storage</Trans>
                    </Button>
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Add storage</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit as any)}>
                        <ResponsiveDialogBody className={'space-y-4'}>
                            {isError ? (
                                /*
                                 * The list is the whole dialog, so a node that
                                 * cannot be reached has to say so. Falling
                                 * through to the empty state would report
                                 * "Proxmox has no storage" when the truth is
                                 * that nobody asked it successfully.
                                 */
                                <SimpleEmptyState
                                    className={'py-6'}
                                    illustration={'none'}
                                    icon={IconPlugConnectedX}
                                    title={t`Couldn’t reach this node`}
                                    description={t`Check that the node is online, then try again.`}
                                />
                            ) : isLoading ? (
                                <div className={'flex flex-col gap-2'}>
                                    {Array.from({ length: 3 }, (_, index) => (
                                        <Skeleton
                                            key={index}
                                            className={'h-14'}
                                        />
                                    ))}
                                </div>
                            ) : candidates.length === 0 ? (
                                /*
                                 * Two different empty states, because they call
                                 * for different actions: one is finished, the
                                 * other means the work has to happen in Proxmox
                                 * first.
                                 */
                                reported?.length ? (
                                    <SimpleEmptyState
                                        className={'py-6'}
                                        illustration={'none'}
                                        icon={IconDatabase}
                                        title={t`Every storage is added`}
                                    />
                                ) : (
                                    <SimpleEmptyState
                                        className={'py-6'}
                                        illustration={'none'}
                                        icon={IconDatabase}
                                        title={t`No storage on this node`}
                                        description={t`Create a storage in Proxmox first.`}
                                    />
                                )
                            ) : (
                                <RadioGroup
                                    className={'gap-2'}
                                    value={picked ?? ''}
                                    onValueChange={value =>
                                        setPicked(value as string)
                                    }
                                >
                                    {candidates.map(storage => (
                                        <StorageChoice
                                            key={storage.name}
                                            storage={storage}
                                        />
                                    ))}
                                </RadioGroup>
                            )}

                            {picked && (
                                <FieldGroup>
                                    {isBackupServer && (
                                        <Alert>
                                            <AlertDescription>
                                                <Trans>
                                                    Give each node or cluster
                                                    that uses this backup server
                                                    its own namespace. If the
                                                    backups are encrypted, keep
                                                    a copy of the key: without
                                                    it they can’t be restored.
                                                </Trans>
                                            </AlertDescription>
                                        </Alert>
                                    )}
                                    <InputForm
                                        name={'displayName'}
                                        label={t`Display name`}
                                        placeholder={picked}
                                    />
                                    <InputForm
                                        name={'description'}
                                        label={t`Description`}
                                    />
                                    <CardContent variant={'flush'}>
                                        <LimitField
                                            name={'reservedBytes'}
                                            label={t`Reserved headroom`}
                                            suffix={'GiB'}
                                            offLabel={t`None`}
                                            offValue={null}
                                            min={0}
                                        />
                                    </CardContent>
                                </FieldGroup>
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
                                <Trans>Add storage</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default CreateStorageModal
