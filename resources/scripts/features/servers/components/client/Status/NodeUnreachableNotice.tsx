import { Trans } from '@lingui/react/macro'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'

/**
 * Above every page of a server whose node doesn't answer. The specifications,
 * addresses, backups and activity are the panel's own records and still show;
 * the rest of the page has nothing to read.
 */
const NodeUnreachableNotice = () => (
    <Alert variant={'warning'}>
        <AlertTitle>
            <Trans>This server's node can't be reached</Trans>
        </AlertTitle>
        <AlertDescription>
            <Trans>
                Convoy can't tell whether the server is running. Power actions,
                the console, usage and firewall changes don't work until the
                node is back.
            </Trans>
        </AlertDescription>
    </Alert>
)

export default NodeUnreachableNotice
