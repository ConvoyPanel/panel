import { Trans, useLingui } from '@lingui/react/macro'
import { useWatch } from 'react-hook-form'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { CheckboxForm } from '@/components/ui/Forms'

import AccountPassword from '../AccountPassword'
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
    const { t } = useLingui()
    const deferredOsSelection = useWatch({ name: 'deferredOsSelection' })
    useStartFollowsDeferral()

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
                        <AccountPassword />
                        <ProvisionerFields />
                    </CardContent>
                </Card>
            )}
        </>
    )
}

export default OperatingSystemStep
