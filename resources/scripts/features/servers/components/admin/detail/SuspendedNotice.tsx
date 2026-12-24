import Can from '@/features/auth/components/Can.tsx'
import {
    canSetSuspension,
    useUnsuspend,
} from '@/features/servers/components/admin/use-server-suspension.tsx'
import type { Server } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { Trans } from '@lingui/react/macro'

import { formatDay } from '@/lib/dates.ts'

import { Button } from '@/components/ui/Button'
import { NoticeLine } from '@/components/ui/Notice'

/**
 * Who suspended the server, when and why. The Suspended badge is right above
 * it, so the line doesn't say the word again.
 */
const SuspendedNotice = ({ server }: { server: Server }) => {
    const { unsuspend, isPending } = useUnsuspend()

    if (!server.suspendedAt) return null

    const by = server.suspendedBy ? isolate(server.suspendedBy) : null
    const date = formatDay(new Date(server.suspendedAt))

    return (
        <NoticeLine
            action={
                <Can permission='servers.manage'>
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        // A phone has it as a large button below.
                        className={'max-sm:hidden'}
                        disabled={isPending || !canSetSuspension(server)}
                        onClick={() => unsuspend(server)}
                    >
                        <Trans>Unsuspend</Trans>
                    </Button>
                </Can>
            }
        >
            {by ? (
                <Trans>
                    Suspended by {by} on {date}.
                </Trans>
            ) : (
                <Trans>Suspended on {date}.</Trans>
            )}
            {server.suspensionReason && (
                <>
                    {' '}
                    <bdi>{server.suspensionReason}</bdi>
                </>
            )}
        </NoticeLine>
    )
}

export default SuspendedNotice
