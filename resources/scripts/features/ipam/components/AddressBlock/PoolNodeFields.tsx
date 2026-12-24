import PoolVlanPicker from '@/features/ipam/components/AddressBlock/PoolVlanPicker.tsx'
import VlanFormModal from '@/features/nodes/components/Network/VlanFormModal.tsx'
import { useNetworkInterfaces } from '@/features/nodes/network-interfaces/api.ts'
import NetworkInterfacePicker from '@/features/servers/components/admin/Create/pickers/NetworkInterfacePicker.tsx'
import NodePicker from '@/features/servers/components/admin/Create/pickers/NodePicker.tsx'
import { useEffect } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

/** The bridge whose servers use a pool, and the VLAN on it. Needs `PoolVlanDialog` beside the form. */
const PoolNodeFields = () => {
    const { setValue } = useFormContext()
    const [nodeId, networkInterfaceId] = useWatch({
        name: ['nodeId', 'networkInterfaceId'],
    }) as [string, string]
    const { data: interfaces } = useNetworkInterfaces(
        nodeId ? Number(nodeId) : null
    )
    const bridge = interfaces?.find(
        item => String(item.id) === networkInterfaceId
    )

    // A VLAN only means something on the bridge it was picked for.
    useEffect(() => {
        setValue('vlanTag', '')
    }, [setValue, networkInterfaceId])

    return (
        <>
            <div className={'grid items-start gap-4 sm:grid-cols-2'}>
                {/* Half the width: no room for its tags. */}
                <NodePicker showTags={false} />
                <NetworkInterfacePicker
                    nodeId={nodeId ? Number(nodeId) : null}
                />
            </div>
            {bridge?.isVlanAware && (
                <PoolVlanPicker networkInterface={bridge} />
            )}
        </>
    )
}

/**
 * Declares a VLAN the bridge doesn't have yet, and picks it. Beside the form
 * rather than in it: a form's submit event passes through React to the forms
 * around it.
 */
export const PoolVlanDialog = () => {
    const { setValue } = useFormContext()

    return (
        <VlanFormModal
            mode={'create'}
            onSaved={vlan => setValue('vlanTag', String(vlan.tag))}
        />
    )
}

export default PoolNodeFields
