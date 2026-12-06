import { useNetworkInterfaces } from '@/features/nodes/network-interfaces/api.ts'
import { useEffect } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { InputForm } from '@/components/ui/Forms'

import NetworkInterfacePicker from '../pickers/NetworkInterfacePicker'
import VlanPicker from '../pickers/VlanPicker'

/** Step 3: the bridge, its VLAN, and how many addresses come with it. */
const NetworkStep = () => {
    const { setValue } = useFormContext()
    const [nodeId, networkInterfaceId, vlanTag] = useWatch({
        name: ['nodeId', 'networkInterfaceId', 'vlanTag'],
    })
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
            vlan => String(vlan.tag) === String(vlanTag)
        )

        if (!isDeclared) setValue('vlanTag', '')
    }, [interfaces, selectedInterface, vlanTag, setValue])

    return (
        <Card>
            <CardHeader>
                <CardTitle>Network</CardTitle>
            </CardHeader>
            <CardContent className={'flex flex-col gap-4'}>
                <div
                    className={
                        'grid grid-cols-1 items-start gap-4 sm:grid-cols-2'
                    }
                >
                    <NetworkInterfacePicker
                        nodeId={nodeId ? Number(nodeId) : null}
                    />
                    <VlanPicker networkInterface={selectedInterface} />
                </div>
                <div
                    className={
                        'grid grid-cols-1 items-start gap-4 sm:grid-cols-2'
                    }
                >
                    <InputForm
                        name={'addressesIpv4Count'}
                        label={'IPv4 addresses'}
                        inputMode={'numeric'}
                    />
                    <InputForm
                        name={'addressesIpv6Count'}
                        label={'IPv6 addresses'}
                        inputMode={'numeric'}
                    />
                </div>
            </CardContent>
        </Card>
    )
}

export default NetworkStep
