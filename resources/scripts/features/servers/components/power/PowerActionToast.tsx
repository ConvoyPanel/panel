import { isLongWait } from '@/features/servers/power-state.ts'
import type { PendingPowerAction, PowerActionResult } from '@/types/server.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'
import { useEffect, useRef, useState } from 'react'

import { toast } from '@/components/ui/Toast'

type Command = PowerActionResult['command']

const progressLabel: Record<Command, MessageDescriptor> = {
    start: msg`Starting server…`,
    restart: msg`Restarting server…`,
    reset: msg`Restarting server…`,
    resume: msg`Resuming server…`,
    suspend: msg`Suspending server…`,
    shutdown: msg`Shutting down server…`,
    kill: msg`Forcing the server off…`,
}

const successLabel: Record<Command, MessageDescriptor> = {
    start: msg`Server started`,
    restart: msg`Server restarted`,
    reset: msg`Server restarted`,
    resume: msg`Server resumed`,
    suspend: msg`Server suspended`,
    shutdown: msg`Server shut down`,
    kill: msg`Server forced off`,
}

const failureLabel: Record<Command, MessageDescriptor> = {
    start: msg`Couldn't start the server`,
    restart: msg`Couldn't restart the server`,
    reset: msg`Couldn't restart the server`,
    resume: msg`Couldn't resume the server`,
    suspend: msg`Couldn't suspend the server`,
    shutdown: msg`Couldn't shut down the server`,
    kill: msg`Couldn't force the server off`,
}

// Proxmox error strings can be long; keep the toast description readable rather
// than letting a wall of text stretch it.
const MAX_DETAIL = 200

const clock = (seconds: number) =>
    `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`

/** How long a server has been shutting down, counted on from what the panel said. */
export const WaitClock = ({ waitedSeconds }: { waitedSeconds: number }) => {
    const [start] = useState(() => Date.now() - waitedSeconds * 1000)
    const [now, setNow] = useState(() => Date.now())

    useEffect(() => {
        const timer = setInterval(() => setNow(Date.now()), 1000)

        return () => clearInterval(timer)
    }, [])

    return (
        <span role={'timer'}>
            {clock(Math.max(0, Math.floor((now - start) / 1000)))}
        </span>
    )
}

interface Props {
    uuid: string
    state:
        | {
              powerState: string
              pendingPowerAction: PendingPowerAction | null
              lastPowerAction: PowerActionResult | null
          }
        | undefined
    /** Whether to offer Force restart and Force off, which cut the power. */
    canForce: boolean
    onForce: (command: 'reset' | 'kill') => void
}

/**
 * Drives a single loading toast off the polled power-action state, so it works
 * the same whether the action was just started here or was already in flight
 * when the page loaded (a reload re-raises it from `pendingPowerAction`).
 *
 * A server gets five minutes to shut down. After 30 seconds the toast says how
 * long it has been, and offers to cut the power.
 *
 * The toast resolves to success/failure from `lastPowerAction` — but only for
 * the action it was actually showing, so a stale result from an earlier visit
 * can't pop a toast the moment you open a server. It is dismissed on unmount so
 * an in-progress action doesn't trail a spinner across the rest of the app when
 * you navigate away after a quick look.
 *
 * Mount once per server view.
 */
const PowerActionToast = ({ uuid, state, canForce, onForce }: Props) => {
    const { i18n, t } = useLingui()
    const pending = state?.pendingPowerAction ?? null
    const result = state?.lastPowerAction ?? null
    const isLong = isLongWait(state)

    // The action currently shown as in progress, and as what, or null.
    const shownRef = useRef<{ requestedAt: string; isLong: boolean } | null>(
        null
    )
    const onForceRef = useRef(onForce)
    const toastId = `power:${uuid}`

    useEffect(() => {
        onForceRef.current = onForce
    })

    useEffect(() => {
        // Adding under an existing id merges into that toast rather than
        // replacing it, so what the last one set is cleared here instead of
        // bleeding into this one.
        const show = (options: Parameters<typeof toast.add>[0]) =>
            toast.add({
                id: toastId,
                description: undefined,
                timeout: undefined,
                actionProps: undefined,
                ...options,
            })

        const forceButton = (command: Command) =>
            canForce
                ? {
                      children:
                          command === 'restart'
                              ? t`Force restart`
                              : t`Force off`,
                      onClick: () =>
                          onForceRef.current(
                              command === 'restart' ? 'reset' : 'kill'
                          ),
                  }
                : undefined

        if (pending) {
            const shown = shownRef.current

            if (
                shown?.requestedAt === pending.requestedAt &&
                shown.isLong === isLong
            ) {
                return
            }

            shownRef.current = { requestedAt: pending.requestedAt, isLong }
            show(
                isLong
                    ? {
                          title: t`Waiting for shutdown`,
                          description: (
                              <WaitClock
                                  key={pending.requestedAt}
                                  waitedSeconds={pending.waitedSeconds}
                              />
                          ),
                          actionProps: forceButton(pending.command),
                          type: 'loading',
                      }
                    : {
                          title: i18n._(progressLabel[pending.command]),
                          type: 'loading',
                      }
            )

            return
        }

        if (!shownRef.current) return

        // The action we were showing has cleared. Resolve it from the matching
        // result; if none is present, just drop the spinner.
        const finished = shownRef.current.requestedAt
        shownRef.current = null

        if (result?.requestedAt !== finished) {
            toast.close(toastId)
        } else if (result.ok) {
            show({
                title: i18n._(successLabel[result.command]),
                type: 'success',
            })
        } else if (result.timedOut) {
            show({
                title: t`Server didn't shut down in 5 minutes`,
                description:
                    result.command === 'restart'
                        ? t`If it shuts down later, it starts again.`
                        : undefined,
                actionProps: forceButton(result.command),
                timeout: 0,
                type: 'warning',
            })
        } else {
            show({
                title: i18n._(failureLabel[result.command]),
                description:
                    result.exitStatus?.slice(0, MAX_DETAIL) ??
                    result.errorReason ??
                    t`It shut down and didn't start again.`,
                timeout: 8000,
                type: 'error',
            })
        }
    }, [pending, result, isLong, canForce, toastId, i18n, t])

    useEffect(() => {
        return () => {
            toast.close(toastId)
            shownRef.current = null
        }
    }, [toastId])

    return null
}

export default PowerActionToast
