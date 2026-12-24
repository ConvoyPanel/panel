import { useBackupQuota } from '@/features/servers/backups/api.ts'
import OSSelectionForm from '@/features/servers/components/client/Rebuild/OSSelectionForm'
import { useImageGroups } from '@/features/servers/detail/api.ts'
import type { Deployment } from '@/features/servers/types'
import type { Server } from '@/types/server'
import { Trans } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import Skeleton from '@/components/ui/Skeleton'

interface Props {
    server: Server
    /** The install that failed. */
    deployment: Deployment | null
}

/**
 * The install form under a failed install, filled in with what that one was
 * started with, and the way to a backup if there is one to restore. Nothing for
 * someone who can do neither.
 */
const RetryInstallation = ({ server, deployment }: Props) => {
    const canInstall = server.permissions.includes('settings.reinstall')
    const canRestore =
        server.permissions.includes('backup.read') &&
        server.permissions.includes('backup.restore')
    const hasBackups = (useBackupQuota()?.count ?? 0) > 0
    const { data: groups, isError } = useImageGroups(
        canInstall ? server.uuid : undefined
    )

    if (!canInstall && !canRestore) return null

    const restore = canRestore && hasBackups && (
        <Button variant={'outline'} size={'sm'} asChild>
            <Link
                to={'/servers/$serverUuid/backups'}
                params={{ serverUuid: server.uuid }}
            >
                <Trans>Restore a backup</Trans>
            </Link>
        </Button>
    )

    if (!canInstall) return restore ? <div>{restore}</div> : null

    const image = deployment?.image
    const settings = deployment?.settings
    // Left out without stored settings, and then the account's are ticked.
    const sshKeys = settings ? { sshKeys: settings.sshKeys } : undefined
    const group = groups?.find(group =>
        group.definitions?.some(definition => definition.uuid === image?.uuid)
    )

    return (
        <Card className={'max-w-2xl'}>
            <CardHeader>
                <CardTitle>
                    <Trans>Install an operating system</Trans>
                </CardTitle>
                {restore && <CardAction>{restore}</CardAction>}
            </CardHeader>
            <CardContent>
                {/* The first values are read once, so the form waits for the
                    list that says which system the image belongs to. */}
                {groups || isError ? (
                    <OSSelectionForm
                        server={server}
                        initial={
                            deployment && group && image
                                ? {
                                      imageGroupUuid: group.uuid,
                                      imageUuid: image.uuid,
                                      shouldStartOnCompletion:
                                          deployment.shouldStartOnCompletion,
                                      ...(settings?.imageVersionUuid && {
                                          imageVersionUuid:
                                              settings.imageVersionUuid,
                                      }),
                                      provisionerFields: Object.fromEntries(
                                          Object.entries(
                                              settings?.provisionerFields ?? {}
                                          ).map(([key, value]) => [
                                              key,
                                              value ?? undefined,
                                          ])
                                      ),
                                      ...sshKeys,
                                  }
                                : sshKeys
                        }
                    />
                ) : (
                    <Skeleton className={'h-64 w-full'} />
                )}
            </CardContent>
        </Card>
    )
}

export default RetryInstallation
