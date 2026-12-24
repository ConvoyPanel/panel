import { useUnsuspendServer } from '@/features/servers/admin/api.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'

import { formatDay } from '@/lib/dates.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import { NoticeLine } from '@/components/ui/Notice'
import { toast } from '@/components/ui/Toast'

/**
 * Who suspended the server, when and why. The Suspended badge is right above
 * it, so the line doesn't say the word again.
 */
const SuspendedNotice = ({ server }: { server: Server }) => {
    const confirm = useConfirmationStore(store => store.confirm)
    const { mutateAsync: unsuspendServer, isPending } = useUnsuspendServer()

    if (!server.suspendedAt) return null

    const name = isolate(server.name)
    const by = server.suspendedBy ? isolate(server.suspendedBy) : null
    const date = formatDay(new Date(server.suspendedAt))

    // The API starts one that was running, so the confirmation says so.
    const unsuspend = async () => {
        const isDone = await confirm({
            title: t`Unsuspend ${name}?`,
            description: t`Its owner can use it again. It starts if it was running when it was suspended.`,
            confirmText: t`Unsuspend`,
            action: () => unsuspendServer(server.uuid),
            actionError: t`Couldn’t unsuspend the server`,
        })

        if (isDone)
            toast.add({ title: t`Unsuspended ${name}`, type: 'success' })
    }

    return (
        <NoticeLine
            action={
                <Button
                    variant={'outline'}
                    size={'sm'}
                    disabled={
                        isPending ||
                        server.lifecycle === ServerLifecycle.Deleting ||
                        server.lifecycle === ServerLifecycle.DeletionFailed
                    }
                    onClick={unsuspend}
                >
                    <Trans>Unsuspend</Trans>
                </Button>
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
