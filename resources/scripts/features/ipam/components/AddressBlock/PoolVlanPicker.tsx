import { NetworkInterface } from '@/types/network-interface.ts'
import { isolate } from '@/utils/bidi.ts'
import { useFormContext } from 'react-hook-form'

import {
    FormControl,
    FormDescription,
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

/** Base UI reads an empty-string value as no selection, so "any" needs its own. */
const ANY = '__any__'

/**
 * The VLAN a pool serves on a VLAN-aware bridge: any VLAN, or one declared on
 * the bridge. The field is `vlanTag`, '' for any.
 */
const PoolVlanPicker = ({
    networkInterface,
}: {
    networkInterface: NetworkInterface
}) => {
    const { control } = useFormContext()
    const vlans = networkInterface.vlans.filter(
        vlan => vlan.id !== null && vlan.isAllowed
    )
    const items = [
        { value: ANY, label: 'Any VLAN' },
        ...vlans.map(vlan => ({
            value: String(vlan.tag),
            label: vlan.name
                ? `VLAN ${vlan.tag} · ${isolate(vlan.name)}`
                : `VLAN ${vlan.tag}`,
        })),
    ]

    return (
        <FormField
            control={control}
            name={'vlanTag'}
            render={({ field }) => (
                <FormItem>
                    <FormLabel>VLAN</FormLabel>
                    <Select
                        items={items}
                        value={field.value ? String(field.value) : ANY}
                        onValueChange={value =>
                            field.onChange(value === ANY ? '' : value)
                        }
                    >
                        <FormControl>
                            <SelectTrigger className={'w-full'}>
                                <SelectValue />
                            </SelectTrigger>
                        </FormControl>
                        <SelectContent>
                            {items.map(item => (
                                <SelectItem key={item.value} value={item.value}>
                                    {item.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <FormDescription>
                        With a VLAN, only servers on that VLAN get addresses
                        from this pool.
                    </FormDescription>
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

export default PoolVlanPicker
