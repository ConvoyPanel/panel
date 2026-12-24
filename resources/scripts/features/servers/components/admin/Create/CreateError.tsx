import { Trans } from '@lingui/react/macro'
import { useEffect, useRef } from 'react'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'

/**
 * Why the panel didn't create the server, for a refusal that isn't about a
 * field. It ends the page, above the bar with the Create button, and stays
 * until the next try.
 */
const CreateError = ({ reason }: { reason?: string }) => {
    const ref = useRef<HTMLDivElement>(null)

    useEffect(() => {
        // Not returned: Chrome answers with a promise, and an effect may only
        // return its cleanup.
        void ref.current?.scrollIntoView({ block: 'nearest' })
    }, [])

    return (
        <Alert ref={ref} variant={'destructive'}>
            <AlertTitle>
                <Trans>Couldn't create the server</Trans>
            </AlertTitle>
            {reason && <AlertDescription>{reason}</AlertDescription>}
        </Alert>
    )
}

export default CreateError
