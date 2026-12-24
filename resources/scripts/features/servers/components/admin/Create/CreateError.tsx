import { Trans } from '@lingui/react/macro'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'

/**
 * Why the panel didn't create the server, for a refusal that isn't about a
 * field. It goes above the Create button and stays until the next try.
 */
const CreateError = ({ reason }: { reason?: string }) => (
    <Alert variant={'destructive'}>
        <AlertTitle>
            <Trans>Couldn't create the server</Trans>
        </AlertTitle>
        {reason && <AlertDescription>{reason}</AlertDescription>}
    </Alert>
)

export default CreateError
