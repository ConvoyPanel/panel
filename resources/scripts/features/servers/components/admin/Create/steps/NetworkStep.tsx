import { useNetworkInterfaces } from '@/features/nodes/network-interfaces/api.ts'
import AddressChecklist from '@/features/servers/addresses/components/AddressChecklist.tsx'
import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect, useRef } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

import NetworkInterfacePicker from '../pickers/NetworkInterfacePicker'
import VlanPicker from '../pickers/VlanPicker'

/** Step 3: the bridge, its VLAN, and the addresses that come with it. */
const NetworkStep = () => {
    const { t } = useLingui()
    const { setValue } = useFormContext()
    const [nodeId, networkInterfaceId, vlanTag, addressMode] = useWatch({
        name: ['nodeId', 'networkInterfaceId', 'vlanTag', 'addressMode'],
    })

    /*
     * Picked addresses are on the bridge and VLAN they were picked from.
     * Moving to another node, bridge or VLAN can leave them unreachable, so
     * they go. Not on the
     * first render: coming back to this step keeps them.
     */
    const placement = `${nodeId}:${networkInterfaceId}:${vlanTag}`
    const lastPlacement = useRef(placement)
    useEffect(() => {
        if (lastPlacement.current === placement) return
        lastPlacement.current = placement
        setValue('addresses', [])
    }, [placement, setValue])
    const { data: interfaces } = useNetworkInterfaces(
        nodeId ? Number(nodeId) : null
    )
    const selectedInterface = interfaces?.find(
        item => item.id.toString() === networkInterfaceId
    )

    /*
     * Drop a tag the current bridge does not declare. A VLAN is declared per
     * interface, so one carried over from another bridge would be rejected
     * (VlanIsDeclaredOnInterface). Checked against the bridge's declarations
     * rather than on every interface change: a preset applies its bridge and
     * its tag together.
     */
    useEffect(() => {
        if (!vlanTag || !interfaces) return

        const isDeclared = (selectedInterface?.vlans ?? []).some(
            vlan =>
                vlan.id !== null &&
                vlan.isAllowed &&
                String(vlan.tag) === String(vlanTag)
        )

        if (!isDeclared) setValue('vlanTag', '')
    }, [interfaces, selectedInterface, vlanTag, setValue])

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Network</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent className={'flex flex-col gap-4'}>
                <div
                    className={
                        'grid grid-cols-1 items-start gap-4 @md:grid-cols-2'
                    }
                >
                    <NetworkInterfacePicker
                        nodeId={nodeId ? Number(nodeId) : null}
                    />
                    <VlanPicker networkInterface={selectedInterface} />
                </div>
                <FormField
                    name={'addressMode'}
                    render={({ field }) => (
                        <FormItem>
                            <FormLabel>
                                <Trans>Addresses</Trans>
                            </FormLabel>
                            <FormControl>
                                <SegmentedControl<string>
                                    value={field.value}
                                    onValueChange={field.onChange}
                                    aria-label={t`How addresses are assigned`}
                                    className={'w-fit'}
                                >
                                    <SegmentedControlItem value={'auto'}>
                                        <Trans>Automatic</Trans>
                                    </SegmentedControlItem>
                                    <SegmentedControlItem value={'manual'}>
                                        <Trans>Manual</Trans>
                                    </SegmentedControlItem>
                                </SegmentedControl>
                            </FormControl>
                        </FormItem>
                    )}
                />
                {addressMode === 'manual' ? (
                    <FormField
                        name={'addresses'}
                        render={({ field }) => (
                            <FormItem>
                                <FormControl>
                                    <AddressChecklist
                                        ref={field.ref}
                                        nodeId={nodeId ? Number(nodeId) : null}
                                        networkInterfaceId={
                                            networkInterfaceId
                                                ? Number(networkInterfaceId)
                                                : null
                                        }
                                        vlanTag={
                                            vlanTag ? Number(vlanTag) : null
                                        }
                                        unavailable={
                                            networkInterfaceId
                                                ? undefined
                                                : t`Select a network interface to see its free addresses.`
                                        }
                                        value={field.value ?? []}
                                        onChange={field.onChange}
                                    />
                                </FormControl>
                                <FormMessage />
                            </FormItem>
                        )}
                    />
                ) : (
                    <div
                        className={
                            'grid grid-cols-1 items-start gap-4 @md:grid-cols-2'
                        }
                    >
                        <InputForm
                            name={'addressesIpv4Count'}
                            label={t`IPv4 addresses`}
                            inputMode={'numeric'}
                        />
                        <InputForm
                            name={'addressesIpv6Count'}
                            label={t`IPv6 addresses`}
                            inputMode={'numeric'}
                        />
                    </div>
                )}
            </CardContent>
        </Card>
    )
}

export default NetworkStep
