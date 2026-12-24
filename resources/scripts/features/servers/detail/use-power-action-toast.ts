import { useServerState } from '@/features/servers/detail/api.ts'
import type { PowerActionResult } from '@/types/server.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'
import { useParams } from '@tanstack/react-router'
import { useEffect, useRef } from 'react'

import { toast } from '@/components/ui/Toast'

type Command = PowerActionResult['command']

const progressLabel: Record<Command, MessageDescriptor> = {
    start: msg`Starting server…`,
    restart: msg`Restarting server…`,
    reset: msg`Resetting server…`,
    resume: msg`Resuming server…`,
    suspend: msg`Suspending server…`,
    shutdown: msg`Shutting down server…`,
    kill: msg`Forcing the server off…`,
}

const successLabel: Record<Command, MessageDescriptor> = {
    start: msg`Server started`,
    restart: msg`Server restarted`,
    reset: msg`Server reset`,
    resume: msg`Server resumed`,
    suspend: msg`Server suspended`,
    shutdown: msg`Server shut down`,
    kill: msg`Server forced off`,
}

const failureLabel: Record<Command, MessageDescriptor> = {
    start: msg`Couldn't start the server`,
    restart: msg`Couldn't restart the server`,
    reset: msg`Couldn't reset the server`,
    resume: msg`Couldn't resume the server`,
    suspend: msg`Couldn't suspend the server`,
    shutdown: msg`Couldn't shut down the server`,
    kill: msg`Couldn't force the server off`,
}

// Proxmox error strings can be long; keep the toast description readable rather
// than letting a wall of text stretch it.
const MAX_DETAIL = 200

/**
 * Drives a single loading toast off the polled power-action state, so it works
 * the same whether the action was just started here or was already in flight
 * when the page loaded (a reload re-raises it from `pendingPowerAction`).
 *
 * The toast resolves to success/failure from `lastPowerAction` — but only for
 * the action it was actually showing, so a stale result from an earlier visit
 * can't pop a toast the moment you open a server. It is dismissed on unmount so
 * an in-progress action doesn't trail a spinner across the rest of the app when
 * you navigate away after a quick look.
 *
 * Mount once per server view (e.g. the overview toolbar).
 */
export const usePowerActionToast = (uuid?: string) => {
    const { i18n } = useLingui()
    const params = useParams({ strict: false }) as { serverUuid?: string }
    const serverUuid = uuid ?? params.serverUuid

    const { data } = useServerState(serverUuid)
    const pending = data?.pendingPowerAction ?? null
    const result = data?.lastPowerAction ?? null

    // requestedAt of the action currently shown as in progress, or null.
    const activeRef = useRef<string | null>(null)
    const toastId = `power:${serverUuid ?? 'unknown'}`

    useEffect(() => {
        if (pending) {
            if (activeRef.current !== pending.requestedAt) {
                activeRef.current = pending.requestedAt
                // Adding under an existing id merges into that toast rather
                // than replacing it, so the fields a previous cycle's failure
                // set are cleared here instead of bleeding into this one.
                toast.add({
                    id: toastId,
                    title: i18n._(progressLabel[pending.command]),
                    description: undefined,
                    timeout: undefined,
                    type: 'loading',
                })
            }
            return
        }

        if (!activeRef.current) return

        // The action we were showing has cleared. Resolve it from the matching
        // result; if none is present, just drop the spinner.
        const finished = activeRef.current
        activeRef.current = null

        if (result && result.requestedAt === finished) {
            if (result.ok) {
                toast.add({
                    id: toastId,
                    title: i18n._(successLabel[result.command]),
                    type: 'success',
                })
            } else {
                toast.add({
                    id: toastId,
                    title: i18n._(failureLabel[result.command]),
                    description: result.exitStatus?.slice(0, MAX_DETAIL),
                    timeout: 8000,
                    type: 'error',
                })
            }
        } else {
            toast.close(toastId)
        }
    }, [pending, result, toastId, i18n])

    useEffect(() => {
        return () => {
            toast.close(toastId)
            activeRef.current = null
        }
    }, [toastId])
}
