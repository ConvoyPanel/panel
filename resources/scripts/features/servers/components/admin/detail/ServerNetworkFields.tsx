import { useNetworkInterfaces } from '@/features/nodes/network-interfaces/api.ts'
import NetworkInterfacePicker from '@/features/servers/components/admin/Create/pickers/NetworkInterfacePicker'
import VlanPicker from '@/features/servers/components/admin/Create/pickers/VlanPicker'
import { Server } from '@/types/server.ts'
import { Trans } from '@lingui/react/macro'
import { useEffect, useRef } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'

/**
 * The bridge and VLAN of a built server, in the Build & limits form. Saving a
 * change moves its NIC; the server's addresses have to come from pools on the
 * new bridge and VLAN.
 */
const ServerNetworkFields = ({ server }: { server: Server }) => {
    const { setValue } = useFormContext()
    const networkInterfaceId = useWatch({ name: 'networkInterfaceId' })
    const { data: interfaces } = useNetworkInterfaces(server.nodeId)
    const selected = interfaces?.find(
        item => item.id.toString() === networkInterfaceId
    )

    // A VLAN is declared per bridge, so another bridge starts untagged. Only
    // on a change the admin made: the server's own tag stays as loaded, even
    // when it isn't declared.
    const last = useRef(networkInterfaceId)
    useEffect(() => {
        if (last.current === networkInterfaceId) return
        if (last.current !== undefined)
            setValue('vlanTag', '', { shouldDirty: true })
        last.current = networkInterfaceId
    }, [networkInterfaceId, setValue])

    return (
        <Card className={'@xl:col-span-2'}>
            <CardHeader>
                <CardTitle>
                    <Trans>Network</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent
                className={'grid grid-cols-1 items-start gap-4 @md:grid-cols-2'}
            >
                <NetworkInterfacePicker nodeId={server.nodeId} />
                <VlanPicker
                    networkInterface={selected}
                    keepTag={
                        selected?.id === server.networkInterfaceId
                            ? server.vlanTag
                            : null
                    }
                />
            </CardContent>
        </Card>
    )
}

export default ServerNetworkFields
