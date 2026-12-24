import {
    useSuspendServer,
    useUnsuspendServer,
} from '@/features/servers/admin/api.ts'
import { listServerNames } from '@/features/servers/server-names.ts'
import { Server } from '@/types/server.ts'
import { settleInTurn } from '@/utils/batches.ts'
import { isolate } from '@/utils/bidi.ts'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { ReactNode } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import { toast } from '@/components/ui/Toast'

import { canSetSuspension } from './use-server-suspension.tsx'

const confirmTitle = (suspend: boolean, servers: Server[]) => {
    const count = servers.length
    if (count === 1) {
        const name = isolate(servers[0].name)

        return suspend ? t`Suspend ${name}?` : t`Unsuspend ${name}?`
    }

    return suspend
        ? plural(count, {
              one: 'Suspend # server?',
              other: 'Suspend # servers?',
          })
        : plural(count, {
              one: 'Unsuspend # server?',
              other: 'Unsuspend # servers?',
          })
}

const doneTitle = (suspend: boolean, servers: Server[]) => {
    const count = servers.length
    if (count === 1) {
        const name = isolate(servers[0].name)

        return suspend ? t`Suspended ${name}` : t`Unsuspended ${name}`
    }

    return suspend
        ? plural(count, {
              one: 'Suspended # server',
              other: 'Suspended # servers',
          })
        : plural(count, {
              one: 'Unsuspended # server',
              other: 'Unsuspended # servers',
          })
}

/** What happens to them. */
const effect = (suspend: boolean, count: number): ReactNode =>
    suspend
        ? plural(count, {
              one: 'The server is stopped without shutting down, and its owner can’t use it until it’s unsuspended. Anything on it that isn’t saved is lost.',
              other: 'The servers are stopped without shutting down, and their owners can’t use them until they’re unsuspended. Anything on them that isn’t saved is lost.',
          })
        : plural(count, {
              one: 'Its owner can use it again. It starts if it was running when it was suspended.',
              other: 'Their owners can use them again. The ones that were running when they were suspended start.',
          })

const failedTitle = (suspend: boolean, failed: Server[]) => {
    const names = listServerNames(failed)

    return suspend
        ? t`Couldn’t suspend ${names}`
        : t`Couldn’t unsuspend ${names}`
}

interface Props {
    servers: Server[]
    onDone?: () => void
}

/**
 * Suspends the selected servers, or lifts it once all of them are suspended.
 * In a mixed selection the suspended ones are left alone, and the
 * confirmation says which.
 */
const ServerBulkSuspension = ({ servers, onDone }: Props) => {
    const confirm = useConfirmationStore(state => state.confirm)
    const { mutateAsync: suspendServer } = useSuspendServer()
    const { mutateAsync: unsuspendServer } = useUnsuspendServer()

    const able = servers.filter(canSetSuspension)
    const deleting = servers.filter(server => !canSetSuspension(server))
    const active = able.filter(server => !server.suspendedAt)
    const suspend = active.length > 0
    const targets = suspend ? active : able
    const suspended = able.length - targets.length

    const run = async () => {
        const deletingNames = listServerNames(deleting)
        let results: PromiseSettledResult<unknown>[] = []

        const confirmed = await confirm({
            title: confirmTitle(suspend, targets),
            description: (
                <>
                    {targets.length > 1 && (
                        <p className='text-foreground'>
                            {listServerNames(targets)}
                        </p>
                    )}
                    <p>{effect(suspend, targets.length)}</p>
                    {suspended > 0 && (
                        <p>
                            {plural(suspended, {
                                one: '# server is suspended already.',
                                other: '# servers are suspended already.',
                            })}
                        </p>
                    )}
                    {deleting.length > 0 && (
                        <p>
                            {plural(deleting.length, {
                                one: `Skipping ${deletingNames}, which is being deleted.`,
                                other: `Skipping ${deletingNames}, which are being deleted.`,
                            })}
                        </p>
                    )}
                </>
            ),
            confirmText: suspend ? t`Suspend` : t`Unsuspend`,
            ...(suspend && { confirmButton: { variant: 'destructive' } }),
            action: async () => {
                results = await settleInTurn(targets, ({ uuid }) =>
                    suspend
                        ? // The question says nothing about an email.
                          suspendServer({ uuid, reason: '', sendEmail: false })
                        : unsuspendServer(uuid)
                )
            },
            placement: 'center',
        })
        if (!confirmed) return

        const failed = targets.filter(
            (_, i) => results[i].status === 'rejected'
        )
        if (failed.length > 0) {
            toast.add({ title: failedTitle(suspend, failed), type: 'error' })

            return
        }

        toast.add({ title: doneTitle(suspend, targets), type: 'success' })
        onDone?.()
    }

    return (
        <Button variant='outline' disabled={targets.length === 0} onClick={run}>
            {suspend || targets.length === 0 ? (
                <Trans>Suspend</Trans>
            ) : (
                <Trans>Unsuspend</Trans>
            )}
        </Button>
    )
}

export default ServerBulkSuspension
