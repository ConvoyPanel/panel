import { Trans, useLingui } from '@lingui/react/macro'
import { useWatch } from 'react-hook-form'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { CheckboxForm } from '@/components/ui/Forms'

import LoginFields from '../LoginFields'
import ProvisionerFields from '../ProvisionerFields'
import ImagePicker from '../pickers/ImagePicker'
import useStartFollowsDeferral from '../use-start-follows-deferral'

/** Step 4: the OS to install, or that the owner picks one later. */
const OperatingSystemStep = () => {
    const { t } = useLingui()
    const deferredOsSelection = useWatch({ name: 'deferredOsSelection' })
    useStartFollowsDeferral()

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Operating system</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent className={'flex flex-col gap-4'}>
                <ImagePicker />
                {!deferredOsSelection && (
                    <>
                        <LoginFields />
                        <ProvisionerFields />
                        <CheckboxForm
                            name={'shouldStartOnCompletion'}
                            label={t`Start once the install finishes`}
                        />
                    </>
                )}
            </CardContent>
        </Card>
    )
}

export default OperatingSystemStep
