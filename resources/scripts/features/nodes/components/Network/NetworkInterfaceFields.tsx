import { useFormContext } from 'react-hook-form'

import { FieldGroup } from '@/components/ui/Field'
import { CheckboxForm, InputForm, TextareaForm } from '@/components/ui/Forms'

/**
 * The fields adding and editing a network interface share. The default tag
 * only means something on a VLAN-aware bridge, so it appears once the box is
 * ticked.
 */
const NetworkInterfaceFields = () => {
    const { watch } = useFormContext()
    const isVlanAware = watch('isVlanAware')

    return (
        <FieldGroup>
            <InputForm
                name={'name'}
                label={'Name'}
                placeholder={'vmbr0'}
                autoComplete={'off'}
            />
            <TextareaForm name={'description'} label={'Description'} />
            <CheckboxForm
                name={'isVlanAware'}
                label={'VLAN-aware'}
                description={'Match the bridge’s setting in Proxmox.'}
            />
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
        </FieldGroup>
    )
}

export default NetworkInterfaceFields
