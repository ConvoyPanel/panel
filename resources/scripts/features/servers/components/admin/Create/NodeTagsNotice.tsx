import { Trans } from '@lingui/react/macro'
import { useWatch } from 'react-hook-form'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'

import { useNodeOptions } from './pickers/NodePicker'

/**
 * Says so when the chosen node lacks tags the preset asks for. On the stepped
 * page the node is picked before the preset and by hand, so it isn't changed
 * from under the operator the way the quick dialog's own pick is.
 */
const NodeTagsNotice = ({ onChangeNode }: { onChangeNode?: () => void }) => {
    const [nodeId, nodeTags] = useWatch({ name: ['nodeId', 'nodeTags'] })
    const { data } = useNodeOptions()
    const node = data?.items.find(item => String(item.id) === nodeId)
    const missing = ((nodeTags ?? []) as string[]).filter(
        tag => !node?.tags.includes(tag)
    )

    if (!node || missing.length === 0) return null

    const name = node.displayName
    const tags = missing.join(', ')

    return (
        <Alert variant={'warning'}>
            <AlertTitle>
                <Trans>
                    <bdi>{name}</bdi> isn't tagged {tags}
                </Trans>
            </AlertTitle>
            <AlertDescription>
                <Trans>The preset is for nodes with that tag.</Trans>
            </AlertDescription>
            {onChangeNode && (
                <AlertAction>
                    <Button
                        type={'button'}
                        variant={'outline'}
                        size={'sm'}
                        onClick={onChangeNode}
                    >
                        <Trans>Change node</Trans>
                    </Button>
                </AlertAction>
            )}
        </Alert>
    )
}

export default NodeTagsNotice
