import { useWatch } from 'react-hook-form'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { CheckboxForm, InputForm } from '@/components/ui/Forms'

import ProvisionerFields from '../ProvisionerFields'
import ImagePicker from '../pickers/ImagePicker'
import useStartFollowsDeferral from '../use-start-follows-deferral'

/**
 * Step 4: the OS to install, or that the owner picks one later.
 *
 * The choice leads because it decides whether the image and its password
 * are asked for at all; switching it hides what is under it rather than
 * moving the box that was just clicked.
 */
const OperatingSystemStep = () => {
    const deferredOsSelection = useWatch({ name: 'deferredOsSelection' })
    useStartFollowsDeferral()

    const builds = !deferredOsSelection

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
