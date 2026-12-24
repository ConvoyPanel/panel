import { Trans } from '@lingui/react/macro'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'

/**
 * Above every page of a server whose VM is gone from its node. Only an
 * administrator can do something about that.
 */
const GuestMissingNotice = () => (
    <Alert variant={'destructive'}>
        <AlertTitle>
            <Trans>This server isn't available</Trans>
        </AlertTitle>
        <AlertDescription>
            <Trans>
                Convoy can't find its virtual machine on the node. An
                administrator has to restore it from a backup. Until then it
                can't be started or changed.
            </Trans>
        </AlertDescription>
    </Alert>
)

export default GuestMissingNotice
