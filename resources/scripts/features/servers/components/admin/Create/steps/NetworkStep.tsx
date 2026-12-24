import { useNetworkInterfaces } from '@/features/nodes/network-interfaces/api.ts'
import AddressChecklist from '@/features/servers/addresses/components/AddressChecklist.tsx'
import { countVersions } from '@/features/servers/networking/address-labels.ts'
import { placementQuery } from '@/features/servers/placement/api.ts'
import { networkFree } from '@/features/servers/placement/network-label.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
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

const toCount = (value: unknown) =>
    Math.min(100, Math.max(0, Math.trunc(Number(value) || 0)))

/** Step 3: the bridge, its VLAN, and the addresses that come with it. */
const NetworkStep = () => {
    const { t } = useLingui()
    const { setValue } = useFormContext()
    const [
        nodeId,
        networkInterfaceId,
        vlanTag,
        addressMode,
        addresses,
        ipv4Count,
        ipv6Count,
    ] = useWatch({
        name: [
            'nodeId',
            'networkInterfaceId',
            'vlanTag',
            'addressMode',
            'addresses',
            'addressesIpv4Count',
            'addressesIpv6Count',
        ],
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

    const counts =
        addressMode === 'manual'
            ? countVersions(addresses ?? [])
            : { ipv4: Number(ipv4Count), ipv6: Number(ipv6Count) }

    const { data: options } = useQuery({
        ...placementQuery({
            nodeId: Number(nodeId),
            // Listed even if the bridge is kept out of placement.
            network: networkInterfaceId
                ? {
                      networkInterfaceId: Number(networkInterfaceId),
                      vlanTag: vlanTag ? Number(vlanTag) : null,
                  }
                : null,
            ipv4Count: addressMode === 'manual' ? 0 : toCount(ipv4Count),
            ipv6Count: addressMode === 'manual' ? 0 : toCount(ipv6Count),
        }),
        enabled: !!nodeId,
    })
    const free = (interfaceId: number, tag: number | null) => {
        const network = options?.networks.find(
            item =>
                item.networkInterfaceId === interfaceId && item.vlanTag === tag
        )

        return network
            ? networkFree(network, {
                  ipv4Count: counts.ipv4,
                  ipv6Count: counts.ipv6,
              })
            : null
    }

    /*
     * A bridge whose only free addresses are on one VLAN starts on that one,
     * as the panel would place it. Not over a choice made here.
     */
    const hasPickedVlan = useRef(!!vlanTag)
    const onBridge = (options?.networks ?? []).filter(
        item => String(item.networkInterfaceId) === networkInterfaceId
    )
    const enough = onBridge.filter(({ hasEnough }) => hasEnough)
    const onlyVlan = enough.length === 1 ? enough[0]!.vlanTag : null
    useEffect(() => {
        if (hasPickedVlan.current || vlanTag || onlyVlan === null) return

        setValue('vlanTag', String(onlyVlan))
    }, [onlyVlan, vlanTag, setValue])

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
                        free={id => free(id, null)}
                    />
                    <VlanPicker
                        networkInterface={selectedInterface}
                        free={
                            selectedInterface &&
                            (tag => free(selectedInterface.id, tag))
                        }
                        onPick={() => {
                            hasPickedVlan.current = true
                        }}
                    />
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
                {(counts.ipv4 > 1 || counts.ipv6 > 1) && (
                    <p className={'text-hint text-muted-foreground'}>
                        <Trans>
                            Cloud-init sets up one address of each version. The
                            others have to be set up in the server’s operating
                            system.
                        </Trans>
                    </p>
                )}
            </CardContent>
        </Card>
    )
}

export default NetworkStep
