import { storageTitle } from '@/features/nodes/components/Storages/StorageCells.tsx'
import { useStorages } from '@/features/nodes/storages/api.ts'
import { Storage } from '@/features/nodes/types'
import { Trans, useLingui } from '@lingui/react/macro'
import byteSize from 'byte-size'
import { useEffect } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/Select'

interface StoragePickerProps {
    nodeId: number | null
    requiredContentTypes?: (keyof Storage)[]
    // The form field this picker binds to. Defaults to the create form's
    // primary `storageId`; the secondary-disk field array passes a nested path
    // such as `disks.0.storageId`.
    name?: string
    label?: string
    /**
     * The field with the disk's size in GiB, or its size in bytes when it
     * exists already. A storage it doesn't fit on can't be picked.
     */
    sizeName?: string
    bytes?: number
}

/**
 * What the panel would still put on the storage: what is free there now, and
 * no more than its overallocation leaves. The API checks a new disk against
 * the same two (StorageCapacityService). Null when the node hasn't said.
 */
const room = (storage: Storage): number | null => {
    const left =
        storage.overallocate === null || storage.physicalTotal === null
            ? null
            : Math.max(
                  0,
                  Math.floor(
                      storage.physicalTotal * (1 + storage.overallocate / 100)
                  ) - storage.committedByConvoy
              )

    if (storage.freeForConvoy === null) return left

    return left === null
        ? storage.freeForConvoy
        : Math.min(left, storage.freeForConvoy)
}

const iec = (bytes: number) => byteSize(bytes, { units: 'iec' }).toString()

const StoragePicker = ({
    nodeId,
    requiredContentTypes,
    name = 'storageId',
    label,
    sizeName = name === 'storageId'
        ? 'disk'
        : name.replace(/storageId$/, 'size'),
    bytes,
}: StoragePickerProps) => {
    const { t } = useLingui()
    const { control, setValue } = useFormContext()
    const value = useWatch({ name })
    const entered = Number(useWatch({ name: sizeName })) || 0
    const size = bytes ?? entered * 1024 ** 3
    const { data: storages, isLoading } = useStorages(nodeId ?? undefined)

    const filteredStorages = storages?.filter(storage => {
        if (!requiredContentTypes) return true
        return requiredContentTypes.every(type => storage[type] === true)
    })
    // Plain labels: the trigger shows the name on one line, the list shows
    // the free space under it.
    const items = (filteredStorages ?? []).map(storage => ({
        value: storage.id.toString(),
        label: storageTitle(storage),
    }))

    // A node with one place to put the disk has nothing to choose.
    const only = filteredStorages?.length === 1 ? filteredStorages[0] : null
    useEffect(() => {
        if (only && !value) setValue(name, only.id.toString())
    }, [only, value, name, setValue])

    return (
        <FormField
            control={control}
            name={name}
            render={({ field }) => (
                <FormItem>
                    <FormLabel>{label ?? t`Storage`}</FormLabel>
                    <Select
                        items={items}
                        onValueChange={field.onChange}
                        // Controlled, not `defaultValue`: the field is also
                        // written from outside the picker (applying a preset,
                        // a form reset), and an uncontrolled Select would keep
                        // showing the placeholder over a real value.
                        value={field.value || null}
                        disabled={!nodeId || isLoading}
                    >
                        <FormControl>
                            <SelectTrigger className={'w-full'}>
                                <SelectValue
                                    placeholder={
                                        filteredStorages?.length === 0
                                            ? t`No storages`
                                            : t`Select a storage`
                                    }
                                />
                            </SelectTrigger>
                        </FormControl>
                        <SelectContent alignItemWithTrigger={false}>
                            {(filteredStorages ?? []).map(storage => {
                                const left = room(storage)
                                const free = left === null ? null : iec(left)
                                const given = iec(storage.committedByConvoy)
                                const total = iec(
                                    storage.physicalTotal ?? storage.size
                                )

                                return (
                                    <SelectItem
                                        key={storage.id}
                                        value={storage.id.toString()}
                                        disabled={left !== null && size > left}
                                    >
                                        <span
                                            className={'flex min-w-0 flex-col'}
                                        >
                                            <span
                                                className={
                                                    'truncate font-medium'
                                                }
                                            >
                                                {storageTitle(storage)}
                                            </span>
                                            <span
                                                className={
                                                    'text-hint text-muted-foreground tabular-nums'
                                                }
                                            >
                                                {free === null ? (
                                                    <Trans>
                                                        Free space unknown
                                                    </Trans>
                                                ) : (
                                                    <Trans>{free} free</Trans>
                                                )}
                                            </span>
                                            <span
                                                className={
                                                    'text-hint text-muted-foreground tabular-nums'
                                                }
                                            >
                                                <Trans>
                                                    {given} of {total} handed
                                                    out
                                                </Trans>
                                            </span>
                                        </span>
                                    </SelectItem>
                                )
                            })}
                        </SelectContent>
                    </Select>
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

export default StoragePicker
