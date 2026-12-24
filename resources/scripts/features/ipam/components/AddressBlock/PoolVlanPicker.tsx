import useVlansModalStore from '@/features/nodes/hooks/use-vlans-modal-store.ts'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import { NetworkInterface } from '@/types/network-interface.ts'
import { isolate } from '@/utils/bidi.ts'
import { Trans, useLingui } from '@lingui/react/macro'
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
    const { t } = useLingui()
    const { control } = useFormContext()
    const openModal = useOpenModal(useVlansModalStore)
    const vlans = networkInterface.vlans.filter(
        vlan => vlan.id !== null && vlan.isAllowed
    )
    const items = [
        { value: ANY, label: t`Any VLAN` },
        ...vlans.map(({ name, tag }) => ({
            value: String(tag),
            label: [t`VLAN ${tag}`, name && isolate(name)]
                .filter(Boolean)
                .join(' · '),
        })),
    ]

    return (
        <FormField
            control={control}
            name={'vlanTag'}
            render={({ field }) => (
                <FormItem>
                    <div className={'flex items-center justify-between gap-2'}>
                        <FormLabel>VLAN</FormLabel>
                        <button
                            type={'button'}
                            className={
                                'text-hint text-muted-foreground hover:text-foreground cursor-pointer underline-offset-4 hover:underline'
                            }
                            onClick={() =>
                                openModal('create', {
                                    networkInterface,
                                    vlan: null,
                                })
                            }
                        >
                            <Trans>Declare VLAN</Trans>
                        </button>
                    </div>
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
                        <Trans>
                            With a VLAN, only servers on that VLAN get addresses
                            from this pool.
                        </Trans>
                    </FormDescription>
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

export default PoolVlanPicker
