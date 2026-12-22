import ServerHeading from '@/features/servers/components/client/Overview/ServerHeading.tsx'
import OSSelectionForm from '@/features/servers/components/client/Rebuild/OSSelectionForm'
import { Server } from '@/types/server'
import { Trans } from '@lingui/react/macro'

import { Badge } from '@/components/ui/Badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'

interface DeferredOSSelectionProps {
    server?: Server
}

/** A server created without an operating system: pick one to install it. */
const DeferredOSSelection = ({ server }: DeferredOSSelectionProps) => {
    if (!server) return null

    return (
        <>
            <ServerHeading
                name={server.name}
                hostname={server.hostname}
                state={undefined}
                hideState
                conditions={
                    <Badge variant={'neutral'}>
                        <Trans>Awaiting OS selection</Trans>
                    </Badge>
                }
            />
            <Card className={'max-w-2xl'}>
                <CardHeader>
                    <CardTitle>
                        <Trans>Install an operating system</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <OSSelectionForm server={server} />
                </CardContent>
            </Card>
        </>
    )
}

export default DeferredOSSelection
