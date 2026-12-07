import { useFormContext } from 'react-hook-form'

import { FieldGroup } from '@/components/ui/Field'
import {
    CheckboxForm,
    InputForm,
    LimitField,
    TextareaForm,
} from '@/components/ui/Forms'

/**
 * The fields adding and editing a network interface share. The default tag
 * only means something on a VLAN-aware bridge, so it appears once the box is
 * ticked.
 *
 * `fromNode` is for a bridge picked from the node's own list: its name and
 * VLAN mode came from Proxmox, so they aren't offered for editing.
 */
/**
 * Port forwarding settings, shared with the NAT network form. The range is
 * what customers may pick public ports from.
 */
export const PortForwardingFields = () => {
    const { watch } = useFormContext()
    const isForwardingPorts = watch('isForwardingPorts')

    return (
        <>
            <CheckboxForm
                name={'isForwardingPorts'}
                label={'Port forwarding'}
                description={
                    'Let customers forward public ports on this node to their servers.'
                }
            />
            {isForwardingPorts && (
                <>
                    <div className={'grid grid-cols-2 items-start gap-4'}>
                        <InputForm
                            name={'portForwardStart'}
                            label={'First port'}
                            type={'number'}
                            min={1}
                            max={65535}
                            placeholder={'20000'}
                        />
                        <InputForm
                            name={'portForwardEnd'}
                            label={'Last port'}
                            type={'number'}
                            min={1}
                            max={65535}
                            placeholder={'29999'}
                        />
                    </div>
                    <LimitField
                        name={'portForwardLimit'}
                        label={'Forwards per server'}
                        offLabel={'Unlimited'}
                        offValue={null}
                        min={1}
                        className={'px-0'}
                    />
                    <InputForm
                        name={'publicAddress'}
                        label={'Public address'}
                        placeholder={'The node’s address'}
                        description={'Shown to customers with their forwards.'}
                        autoComplete={'off'}
                    />
                </>
            )}
        </>
    )
}

const NetworkInterfaceFields = ({
    fromNode = false,
}: {
    fromNode?: boolean
}) => {
    const { watch } = useFormContext()
    const isVlanAware = watch('isVlanAware')

    return (
        <FieldGroup>
            {!fromNode && (
                <InputForm
                    name={'name'}
                    label={'Name'}
                    placeholder={'vmbr0'}
                    autoComplete={'off'}
                />
            )}
            <TextareaForm name={'description'} label={'Description'} />
            {!fromNode && (
                <CheckboxForm
                    name={'isVlanAware'}
                    label={'VLAN-aware'}
                    description={'Match the bridge’s setting in Proxmox.'}
                />
            )}
            {isVlanAware && (
                <InputForm
                    name={'vlanTag'}
                    label={'Default VLAN tag'}
                    type={'number'}
                    min={1}
                    max={4094}
                    placeholder={'None'}
                    description={
                        'Servers on this bridge use this tag unless they set their own.'
                    }
                />
            )}
            <PortForwardingFields />
        </FieldGroup>
    )
}

export default NetworkInterfaceFields
