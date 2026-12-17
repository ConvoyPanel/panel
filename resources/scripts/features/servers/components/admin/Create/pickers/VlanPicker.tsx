import { NetworkInterface } from '@/types/network-interface.ts'
import { useFormContext } from 'react-hook-form'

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

/**
 * Base UI reads an empty-string option value as "no selection", so inheriting
 * needs a value of its own. It maps back to '' on the way out, which is what
 * the schema preprocesses to a null `vlan_tag`.
 */
const INHERIT = '__inherit__'

interface Props {
    networkInterface?: NetworkInterface
}

/**
 * A server can only be put on a VLAN that has been declared on its bridge, so
 * this is a picker over the registry rather than a free-text tag box. The
 * matching server-side rule is `VlanIsDeclaredOnInterface`.
 */
const VlanPicker = ({ networkInterface }: Props) => {
    const { control } = useFormContext()

    // Declared and allowed only. An undeclared VLAN is listed on the Network
    // page because servers are already on it, but it has no `vlans` row, and
    // a declared one the bridge doesn't allow in Proxmox can't carry traffic.
    // Offering either would hand the user a choice `VlanIsDeclaredOnInterface`
    // then rejects.
    const vlans = (networkInterface?.vlans ?? []).filter(
        vlan => vlan.id !== null && vlan.isAllowed
    )
    const isTrunk = networkInterface?.isVlanAware ?? false
    const disabled = !isTrunk || vlans.length === 0

    // What the server gets when no VLAN is picked: the bridge's own tag.
    const inheritLabel = networkInterface?.vlanTag
        ? `Bridge default (VLAN ${networkInterface.vlanTag})`
        : 'Untagged'

    // Shown in place of a choice when there is none to make.
    const placeholder = !networkInterface
        ? 'No VLAN'
        : isTrunk && vlans.length === 0
          ? 'No VLANs declared'
          : inheritLabel

    // Passed to `Select` as well as rendered: Base UI resolves the trigger's
    // label from this list, and without it the raw value (the sentinel) shows.
    const items = [
        { value: INHERIT, label: inheritLabel },
        ...vlans.map(vlan => ({
            value: String(vlan.tag),
            label: `VLAN ${vlan.tag}`,
        })),
    ]
    const names = new Map(vlans.map(vlan => [String(vlan.tag), vlan.name]))

    return (
        <FormField
            control={control}
            name={'vlanTag'}
            render={({ field }) => (
                <FormItem>
                    <FormLabel>VLAN</FormLabel>
                    <Select
                        items={items}
                        onValueChange={value =>
                            field.onChange(value === INHERIT ? '' : value)
                        }
                        value={
                            disabled
                                ? null
                                : field.value === '' || field.value == null
                                  ? INHERIT
                                  : String(field.value)
                        }
                        disabled={disabled}
                    >
                        <FormControl>
                            <SelectTrigger className={'w-full'}>
                                <SelectValue placeholder={placeholder} />
                            </SelectTrigger>
                        </FormControl>
                        <SelectContent>
                            {items.map(item => (
                                <SelectItem key={item.value} value={item.value}>
                                    <span
                                        className={
                                            'flex w-full items-center justify-between gap-2'
                                        }
                                    >
                                        <span>{item.label}</span>
                                        {item.value !== INHERIT && (
                                            <span
                                                className={
                                                    'text-hint text-muted-foreground'
                                                }
                                            >
                                                {names.get(item.value) ??
                                                    'Unnamed'}
                                            </span>
                                        )}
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

export default VlanPicker
