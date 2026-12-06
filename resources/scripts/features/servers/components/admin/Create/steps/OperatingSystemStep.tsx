import { useEffect, useRef } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { CheckboxForm, InputForm } from '@/components/ui/Forms'

import ProvisionerFields from '../ProvisionerFields'
import ImagePicker from '../pickers/ImagePicker'

/**
 * Step 4: whether anything is installed now, and what.
 *
 * The choices lead because they decide whether the image and its password
 * are asked for at all; switching one hides what is under it rather than
 * moving the box that was just clicked.
 */
const OperatingSystemStep = () => {
    const { setValue } = useFormContext()
    const [deferredOsSelection, shouldCreateVm] = useWatch({
        name: ['deferredOsSelection', 'shouldCreateVm'],
    })
    const wasDeferred = useRef(deferredOsSelection)

    // Handing the choice to the owner means nothing is built now; taking it
    // back restores the build.
    useEffect(() => {
        if (wasDeferred.current === deferredOsSelection) return

        wasDeferred.current = deferredOsSelection
        setValue('shouldCreateVm', !deferredOsSelection)
        setValue('shouldStartOnCompletion', !deferredOsSelection)
    }, [deferredOsSelection, setValue])

    const builds = !deferredOsSelection && shouldCreateVm

    return (
        <>
            <Card>
                <CardHeader>
                    <CardTitle>Install</CardTitle>
                </CardHeader>
                <CardContent className={'flex flex-col gap-2'}>
                    <CheckboxForm
                        name={'deferredOsSelection'}
                        label={'Let the owner choose the OS'}
                    />
                    {!deferredOsSelection && (
                        <CheckboxForm
                            name={'shouldCreateVm'}
                            label={'Create the virtual machine now'}
                        />
                    )}
                    {builds && (
                        <CheckboxForm
                            name={'shouldStartOnCompletion'}
                            label={'Start once the install finishes'}
                        />
                    )}
                </CardContent>
            </Card>
            {builds && (
                <Card>
                    <CardHeader>
                        <CardTitle>Operating system</CardTitle>
                    </CardHeader>
                    <CardContent className={'flex flex-col gap-4'}>
                        <ImagePicker />
                        <InputForm
                            name={'accountPassword'}
                            label={'Root password'}
                            type={'password'}
                            autoComplete={'new-password'}
                        />
                        <ProvisionerFields />
                    </CardContent>
                </Card>
            )}
        </>
    )
}

export default OperatingSystemStep
