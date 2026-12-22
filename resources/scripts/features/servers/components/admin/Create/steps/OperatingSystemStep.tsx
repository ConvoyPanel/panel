import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect, useRef } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { CheckboxForm, InputForm } from '@/components/ui/Forms'

import ProvisionerFields from '../ProvisionerFields'
import ImagePicker from '../pickers/ImagePicker'

/**
 * Step 4: the OS to install, or that the owner picks one later.
 *
 * The choice leads because it decides whether the image and its password
 * are asked for at all; switching it hides what is under it rather than
 * moving the box that was just clicked.
 */
const OperatingSystemStep = () => {
    const { t } = useLingui()
    const { setValue } = useFormContext()
    const deferredOsSelection = useWatch({ name: 'deferredOsSelection' })
    const wasDeferred = useRef(deferredOsSelection)

    // Handing the choice to the owner means nothing is built now; taking it
    // back restores the build.
    useEffect(() => {
        if (wasDeferred.current === deferredOsSelection) return

        wasDeferred.current = deferredOsSelection
        setValue('shouldStartOnCompletion', !deferredOsSelection)
    }, [deferredOsSelection, setValue])

    const builds = !deferredOsSelection

    return (
        <>
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Install</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent className={'flex flex-col gap-2'}>
                    <CheckboxForm
                        name={'deferredOsSelection'}
                        label={t`Let the owner choose the OS`}
                    />
                    {builds && (
                        <CheckboxForm
                            name={'shouldStartOnCompletion'}
                            label={t`Start once the install finishes`}
                        />
                    )}
                </CardContent>
            </Card>
            {builds && (
                <Card>
                    <CardHeader>
                        <CardTitle>
                            <Trans>Operating system</Trans>
                        </CardTitle>
                    </CardHeader>
                    <CardContent className={'flex flex-col gap-4'}>
                        <ImagePicker />
                        <InputForm
                            name={'accountPassword'}
                            label={t`Root password`}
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
