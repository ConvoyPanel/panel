import { useNetworkInterfaces } from '@/features/nodes/network-interfaces/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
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

interface NetworkInterfacePickerProps {
    nodeId: number | null
    /** How many addresses a bridge's own network has free. */
    free?: (networkInterfaceId: number) => string | null
}

const NetworkInterfacePicker = ({
    nodeId,
    free,
}: NetworkInterfacePickerProps) => {
    const { t } = useLingui()
    const { control, setValue } = useFormContext()
    const value = useWatch({ name: 'networkInterfaceId' })
    const { data, isLoading } = useNetworkInterfaces(nodeId)
    const items = (data ?? []).map(item => ({
        value: item.id.toString(),
        label: item.name,
    }))

    // One bridge on the node: nothing to choose.
    const usable = data?.filter(item => !item.isMissing)
    const only = usable?.length === 1 ? usable[0] : null
    useEffect(() => {
        if (only && !value) setValue('networkInterfaceId', only.id.toString())
    }, [only, value, setValue])

    return (
        <FormField
            control={control}
            name='networkInterfaceId'
            render={({ field }) => (
                <FormItem>
                    <FormLabel>
                        <Trans>Network interface</Trans>
                    </FormLabel>
                    <Select
                        items={items}
                        onValueChange={field.onChange}
                        // Controlled: the field is also written from outside
                        // the picker (applying a preset), which an
                        // uncontrolled Select would ignore.
                        value={field.value || null}
                        disabled={!nodeId || isLoading}
                    >
                        <FormControl>
                            <SelectTrigger className='w-full'>
                                <SelectValue
                                    placeholder={
                                        data?.length === 0
                                            ? t`No network interfaces`
                                            : t`Select an interface`
                                    }
                                />
                            </SelectTrigger>
                        </FormControl>
                        <SelectContent alignItemWithTrigger={false}>
                            {(data ?? []).map(item => (
                                <SelectItem
                                    key={item.id}
                                    value={item.id.toString()}
                                    disabled={
                                        item.isMissing &&
                                        item.id.toString() !== field.value
                                    }
                                >
                                    <span className='flex w-full items-center justify-between gap-2'>
                                        <span>{item.name}</span>
                                        <span className='text-hint text-muted-foreground tabular-nums'>
                                            {[
                                                item.isMissing
                                                    ? t`Gone from Proxmox`
                                                    : item.vlanTag
                                                      ? `VLAN ${item.vlanTag}`
                                                      : item.isVlanAware
                                                        ? t`Untagged`
                                                        : t`No VLAN`,
                                                // A trunk's VLANs have their
                                                // own counts, in the next
                                                // field.
                                                !item.isMissing &&
                                                    item.vlans.length === 0 &&
                                                    free?.(item.id),
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </span>
                                    </span>
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

export default NetworkInterfacePicker
