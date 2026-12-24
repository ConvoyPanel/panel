import ServerHeading from '@/features/servers/components/client/Overview/ServerHeading.tsx'
import OSSelectionForm from '@/features/servers/components/client/Rebuild/OSSelectionForm'
import { Server } from '@/types/server'
import { Trans, useLingui } from '@lingui/react/macro'

import { Badge } from '@/components/ui/Badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'

interface DeferredOSSelectionProps {
    server?: Server
}

/** A server created without an operating system: pick one to install it. */
const DeferredOSSelection = ({ server }: DeferredOSSelectionProps) => {
    const { t } = useLingui()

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
            {server.permissions.includes('settings.reinstall') ? (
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
            ) : (
                <SimpleEmptyState
                    illustration={'server'}
                    title={t`Waiting for an operating system`}
                    description={t`The server's owner has to choose one. This page follows along when they do.`}
                />
            )}
        </>
    )
}

export default DeferredOSSelection
