import { formatBytes } from '@/features/nodes/components/Storages/StorageCells.tsx'
import useStoragesModalStore from '@/features/nodes/hooks/use-storages-modal-store.ts'
import {
    storageQueries,
    storageSchema,
    updateStorage,
} from '@/features/nodes/storages/api.ts'
import { NodeStorage } from '@/features/nodes/types.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Route as StorageRoute } from '@/routes/_app/admin/nodes.$nodeId/storages.tsx'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { CardContent } from '@/components/ui/Card'
import { Field, FieldGroup, FieldLabel } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm, LimitField, SwitchRow } from '@/components/ui/Forms'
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

const GIB = 1024 ** 3

/** Bytes as the form's GiB, to about a mebibyte. */
const toGib = (bytes: number) =>
    (Math.round((bytes / GIB) * 1000) / 1000).toString()

/**
 * Editing a registered storage.
 *
 * Content types are not on this form. They are declared in Proxmox and read
 * back by the poll, so the six check boxes that used to live here could only
 * restate the host's answer or contradict it -- and contradicting it meant
 * Convoy offering a storage for a job PVE would then refuse.
 */
const EditStorageModal = () => {
    const { t } = useLingui()
    const { nodeId } = StorageRoute.useParams()
    const mutate = useQueryMutator<NodeStorage[]>(
        storageQueries.all(Number(nodeId))
    )
    const {
        open,
        data: storage,
        close,
    } = useModal(useStoragesModalStore, 'edit')

    // Asked for only until Proxmox has said how large the storage is.
    const reportedSize = storage?.physicalTotal

    const form = useForm({
        resolver: zodResolver(storageSchema),
        defaultValues: {
            displayName: '',
            description: '',
            name: '',
            size: '',
            // Off: no headroom (LimitField's off value).
            reservedBytes: null as number | string | null,
            overallocate: null as number | string | null,
            isPlacementTarget: true,
        },
    })

    useEffect(() => {
        if (!storage) return

        form.reset({
            displayName: storage.displayName ?? '',
            description: storage.description ?? '',
            name: storage.name,
            size: toGib(storage.size),
            reservedBytes:
                storage.reservedBytes != null
                    ? toGib(storage.reservedBytes)
                    : null,
            overallocate:
                storage.overallocate != null
                    ? storage.overallocate.toString()
                    : null,
            isPlacementTarget: storage.isPlacementTarget,
        })
    }, [storage])

    const submit = async ({
        size,
        reservedBytes,
        ...data
    }: z.infer<typeof storageSchema>) => {
        if (!storage) return

        try {
            const updatedStorage = await updateStorage(
                Number(nodeId),
                storage.id,
                {
                    size: reportedSize ? storage.size : Math.round(size * GIB),
                    reservedBytes: reservedBytes
                        ? Math.round(reservedBytes * GIB)
                        : null,
                    ...data,
                }
            )

            await mutate(data => {
                if (!data) return

                return data.map(item => {
                    if (item.id === updatedStorage.id) {
                        return updatedStorage
                    }
                    return item
                })
            }, false)

            close()

            toast.add({ title: t`Storage updated`, type: 'success' })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: t`Couldn’t save the storage.`,
                    type: 'error',
                })
            }
        }
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={open => !open && close()}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Edit storage</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit as any)}>
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <InputForm
                                    name={'displayName'}
                                    label={t`Display name`}
                                    placeholder={storage?.name}
                                />
                                <InputForm
                                    name={'description'}
                                    label={t`Description`}
                                />
                                <div className={'grid grid-cols-2 gap-3'}>
                                    <InputForm
                                        name={'name'}
                                        label={t`Proxmox ID`}
                                        autoComplete={'off'}
                                    />
                                    {reportedSize ? (
                                        <Field>
                                            <FieldLabel>
                                                <Trans>Size</Trans>
                                            </FieldLabel>
                                            <p
                                                className={
                                                    'flex h-[34px] items-center tabular-nums'
                                                }
                                            >
                                                {formatBytes(reportedSize)}
                                            </p>
                                        </Field>
                                    ) : (
                                        <InputForm
                                            name={'size'}
                                            label={t`Size`}
                                            type={'number'}
                                            step={'any'}
                                            suffix={'GiB'}
                                        />
                                    )}
                                </div>
                                <CardContent variant={'flush'}>
                                    <LimitField
                                        name={'reservedBytes'}
                                        label={t`Reserved headroom`}
                                        suffix={'GiB'}
                                        offLabel={t`None`}
                                        offValue={null}
                                        min={0}
                                    />
                                    <LimitField
                                        name={'overallocate'}
                                        label={t`Overallocation`}
                                        description={t`How far the disk handed out may exceed the storage’s size. For thin storage, where free space doesn’t show what servers were promised.`}
                                        suffix={'%'}
                                        offLabel={t`No limit`}
                                        offValue={null}
                                        min={0}
                                    />
                                    <SwitchRow
                                        name={'isPlacementTarget'}
                                        label={t`Automatic placement`}
                                        description={t`Off, the panel doesn’t pick this storage for a new server. It can still be chosen by hand.`}
                                    />
                                </CardContent>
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
                                <Trans>Save changes</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default EditStorageModal
