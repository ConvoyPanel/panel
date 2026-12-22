import { useWatch } from 'react-hook-form'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { InputForm } from '@/components/ui/Forms'

import NodeTagsNotice from '../NodeTagsNotice'
import NodePicker from '../pickers/NodePicker'
import StoragePicker from '../pickers/StoragePicker'
import UserPicker from '../pickers/UserPicker'

/** Step 1: who owns it, what it's called, and where it runs. */
const OwnerStep = () => {
    const nodeId = useWatch({ name: 'nodeId' })

    return (
        <>
            <NodeTagsNotice />
            <Card>
                <CardHeader>
                    <CardTitle>Server</CardTitle>
                </CardHeader>
                <CardContent className={'flex flex-col gap-4'}>
                    <div className={'grid grid-cols-1 gap-4 sm:grid-cols-2'}>
                        <UserPicker />
                        <InputForm
                            name={'name'}
                            label={'Server name'}
                            autoComplete={'off'}
                        />
                    </div>
                    <div className={'grid grid-cols-1 gap-4 sm:grid-cols-2'}>
                        <InputForm
                            name={'hostname'}
                            label={'Hostname'}
                            autoComplete={'off'}
                        />
                        <InputForm
                            name={'vmid'}
                            label={'VM ID'}
                            inputMode={'numeric'}
                            autoComplete={'off'}
                            placeholder={'Next free ID'}
                        />
                    </div>
                </CardContent>
            </Card>
            <Card>
                <CardHeader>
                    <CardTitle>Placement</CardTitle>
                </CardHeader>
                <CardContent
                    className={
                        'grid grid-cols-1 items-start gap-4 sm:grid-cols-2'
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
