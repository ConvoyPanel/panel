import ServerTagsField from '@/features/servers/components/admin/detail/ServerTagsField.tsx'
import { Trans, useLingui } from '@lingui/react/macro'
import { useWatch } from 'react-hook-form'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { InputForm } from '@/components/ui/Forms'

import NodeTagsNotice from '../NodeTagsNotice'
import NodePicker from '../pickers/NodePicker'
import StoragePicker from '../pickers/StoragePicker'
import UserPicker from '../pickers/UserPicker'

/** Step 1: who owns it, what it's called, and where it runs. */
const OwnerStep = () => {
    const { t } = useLingui()
    const nodeId = useWatch({ name: 'nodeId' })

    return (
        <>
            <NodeTagsNotice />
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Server</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent className={'flex flex-col gap-4'}>
                    <div className={'grid grid-cols-1 gap-4 @md:grid-cols-2'}>
                        <UserPicker />
                        <InputForm
                            name={'name'}
                            technical
                            label={t`Server name`}
                            autoComplete={'off'}
                        />
                    </div>
                    <div className={'grid grid-cols-1 gap-4 @md:grid-cols-2'}>
                        <InputForm
                            name={'hostname'}
                            technical
                            label={t`Hostname`}
                            autoComplete={'off'}
                        />
                        <InputForm
                            name={'vmid'}
                            label={t`VM ID`}
                            inputMode={'numeric'}
                            autoComplete={'off'}
                            placeholder={t`Next free ID`}
                        />
                    </div>
                    <ServerTagsField />
                </CardContent>
            </Card>
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Placement</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent
                    className={
                        'grid grid-cols-1 items-start gap-4 @md:grid-cols-2'
                    }
                >
                    <NodePicker />
                    <StoragePicker
                        nodeId={nodeId ? Number(nodeId) : null}
                        requiredContentTypes={['storesKvm']}
                    />
                </CardContent>
            </Card>
        </>
    )
}

export default OwnerStep
