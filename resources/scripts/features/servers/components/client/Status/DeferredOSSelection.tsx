import ServerHeading from '@/features/servers/components/client/Overview/ServerHeading.tsx'
import OSSelectionForm from '@/features/servers/components/client/Rebuild/OSSelectionForm'
import { Server } from '@/types/server'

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
                    <Badge variant={'neutral'}>Awaiting OS selection</Badge>
                }
            />
            <Card className={'max-w-2xl'}>
                <CardHeader>
                    <CardTitle>Install an operating system</CardTitle>
                </CardHeader>
                <CardContent>
                    <OSSelectionForm server={server} />
                </CardContent>
            </Card>
        </>
    )
}

export default DeferredOSSelection
