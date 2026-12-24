import { nodeQueries } from '@/features/nodes/api.ts'
import { restrictedVlanTags } from '@/features/nodes/components/Network/bridges.ts'
import { Route as NetworkRoute } from '@/routes/_app/admin/nodes.$nodeId/network.tsx'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { useFormContext } from 'react-hook-form'

import { FieldGroup } from '@/components/ui/Field'
import {
    CheckboxForm,
    InputForm,
    LimitField,
    TextareaForm,
} from '@/components/ui/Forms'
import { NoticeLine } from '@/components/ui/Notice'

/** Reported by an Anchor build that keeps servers from reaching each other by way of the node. */
const SEPARATION_CAPABILITY = 'networking.guest_networks.isolate'

/**
 * Port forwarding settings, shared with the NAT network form. The range is
 * what customers may pick public ports from.
 */
export const PortForwardingFields = () => {
    const { t } = useLingui()
    const { watch } = useFormContext()
    const isForwardingPorts = watch('isForwardingPorts')

    return (
        <>
            <CheckboxForm
                name={'isForwardingPorts'}
                label={t`Port forwarding`}
                description={t`Let customers forward public ports on this node to their servers.`}
            />
            {isForwardingPorts && (
                <>
                    <div className={'grid grid-cols-2 items-start gap-4'}>
                        <InputForm
                            name={'portForwardStart'}
                            label={t`First port`}
                            type={'number'}
                            min={1}
                            max={65535}
                            placeholder={'20000'}
                        />
                        <InputForm
                            name={'portForwardEnd'}
                            label={t`Last port`}
                            type={'number'}
                            min={1}
                            max={65535}
                            placeholder={'29999'}
                        />
                    </div>
                    <LimitField
                        name={'portForwardLimit'}
                        label={t`Forwards per server`}
                        offLabel={t`Unlimited`}
                        offValue={null}
                        min={1}
                        className={'px-0'}
                    />
                    <InputForm
                        name={'publicAddress'}
                        technical
                        label={t`Public address`}
                        placeholder={'203.0.113.10'}
                        description={t`Shown to customers with their forwards. Set it if the panel reaches the node over a private address, or customers only see the port.`}
                        autoComplete={'off'}
                    />
                </>
            )}
        </>
    )
}

/**
 * Whether a NAT network's servers reach each other. `existing` is for a
 * network that has servers, which keep what they started with.
 */
export const ServersReachEachOtherField = ({
    existing = false,
}: {
    existing?: boolean
}) => {
    const { t } = useLingui()
    const { nodeId } = NetworkRoute.useParams()
    const { data: node } = useQuery(nodeQueries.detail(Number(nodeId)))
    const areSeparated =
        useFormContext().watch('serversReachEachOther') === false
    const needsUpdate =
        areSeparated &&
        node?.agentCapabilities.includes(SEPARATION_CAPABILITY) === false

    return (
        <>
            <CheckboxForm
                name={'serversReachEachOther'}
                label={t`Servers can reach each other`}
                description={
                    existing
                        ? t`Over their private addresses on this network, whoever owns them. A change takes effect on a server when it’s next restarted in Convoy.`
                        : t`Over their private addresses on this network, whoever owns them.`
                }
            />
            {needsUpdate && (
                <NoticeLine>
                    <Trans>
                        To keep them apart, this node needs Anchor 0.1.0-alpha.7
                        or later.
                    </Trans>
                </NoticeLine>
            )}
        </>
    )
}

/**
 * The fields adding and editing a network interface share. The default tag
 * only means something on a VLAN-aware bridge, so it appears once the bridge
 * is one.
 *
 * `fromNode` is for a bridge Proxmox lists: its name and VLAN mode come from
 * there, so they aren't offered for editing.
 */
const NetworkInterfaceFields = ({
    fromNode = false,
    allowedVlanTags = null,
    placement = false,
    managedNat = false,
}: {
    fromNode?: boolean
    /** The tags Proxmox lets through the bridge, when it lists it. */
    allowedVlanTags?: string | null
    /** Offer keeping the bridge out of automatic placement. Edit only. */
    placement?: boolean
    /** A NAT network made in Convoy. */
    managedNat?: boolean
}) => {
    const { t } = useLingui()
    const { watch } = useFormContext()
    const isVlanAware = watch('isVlanAware')
    const restricted = restrictedVlanTags(allowedVlanTags)

    return (
        <FieldGroup>
            {!fromNode && (
                <InputForm
                    name={'name'}
                    label={t`Name`}
                    placeholder={'vmbr0'}
                    autoComplete={'off'}
                />
            )}
            <TextareaForm name={'description'} label={t`Description`} />
            {!fromNode && (
                <CheckboxForm
                    name={'isVlanAware'}
                    label={t`VLAN-aware`}
                    description={t`Match the bridge’s setting in Proxmox.`}
                />
            )}
            {isVlanAware && (
                <InputForm
                    name={'vlanTag'}
                    label={t`Default VLAN tag`}
                    type={'number'}
                    min={1}
                    max={4094}
                    placeholder={t`None`}
                    description={
                        restricted
                            ? t`Servers on this bridge use this tag unless they set their own. Proxmox allows ${restricted}.`
                            : t`Servers on this bridge use this tag unless they set their own.`
                    }
                />
            )}
            {placement && (
                <CheckboxForm
                    name={'isPlacementTarget'}
                    label={t`Use for automatic placement`}
                    description={t`Off, the panel doesn’t pick this bridge for a new server. It can still be chosen by hand.`}
                />
            )}
            {managedNat && <ServersReachEachOtherField existing />}
            <PortForwardingFields />
        </FieldGroup>
    )
}

export default NetworkInterfaceFields
