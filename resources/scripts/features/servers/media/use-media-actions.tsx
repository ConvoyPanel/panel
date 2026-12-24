import { consoleLink } from '@/features/servers/components/client/Overview/ConsolePicker.tsx'
import {
    readServerState,
    refreshServer,
    useServer,
} from '@/features/servers/detail/api.ts'
import { mustStayOff } from '@/features/servers/lifecycle.ts'
import {
    type ServerMedia,
    ejectMedia,
    mediaQueries,
    mountMedia,
    unmountMedia,
} from '@/features/servers/media/api.ts'
import { storageQueries } from '@/features/servers/storage/api.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useNavigate } from '@tanstack/react-router'
import { useEffect, useEffectEvent, useState } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import { toast } from '@/components/ui/Toast'

/** An ISO of the library, or the drive one is in. */
type Mounted = { uuid: string } | { drive: string }

interface MountButtonsProps {
    isOff: boolean
    onMount: (restart: boolean) => void
    onCancel: () => void
}

const MountButtons = ({ isOff, onMount, onCancel }: MountButtonsProps) => {
    const isPending = useConfirmationStore(store => store.isPending)
    const [restarts, setRestarts] = useState(true)

    const press = (restart: boolean) => () => {
        setRestarts(restart)
        onMount(restart)
    }

    return (
        <>
            <Button variant={'ghost'} disabled={isPending} onClick={onCancel}>
                <Trans>Cancel</Trans>
            </Button>
            <Button
                variant={'outline'}
                loading={isPending && !restarts}
                disabled={isPending}
                onClick={press(false)}
            >
                <Trans>Only mount</Trans>
            </Button>
            <Button
                loading={isPending && restarts}
                disabled={isPending}
                onClick={press(true)}
            >
                {isOff ? (
                    <Trans>Mount and start</Trans>
                ) : (
                    <Trans>Mount and restart</Trans>
                )}
            </Button>
        </>
    )
}

/** Mount and Eject, the same on the ISO library and on Storage. */
const useMediaActions = (uuid: string) => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const navigate = useNavigate()
    const confirm = useConfirmationStore(store => store.confirm)
    const { data: server } = useServer(uuid)

    const can = (permission: App.Enums.Server.ServerPermission) =>
        server?.permissions.includes(permission) ?? false

    const showRestart = async () => {
        if (can('console.session')) {
            // Not the one used last: boot menus and installers are drawn on
            // the display.
            await navigate(consoleLink(uuid, 'novnc'))
        } else {
            toast.add({
                title: t`ISO mounted`,
                description: t`The server is starting from it.`,
                type: 'success',
            })
        }
    }

    /** The ISO this page waits for. The server restarts from it once its node has it. */
    const [awaited, setAwaited] = useState<string | null>(null)
    // The library asks for it, this only looks.
    const { data: awaitedMount } = useQuery({
        ...mediaQueries.list(uuid),
        enabled: false,
        select: media => {
            const iso = media.find(({ uuid }) => uuid === awaited)
            if (iso?.isRestartPending) return 'pending'

            return iso?.mounted ? 'done' : 'given-up'
        },
    })
    const onCopied = useEffectEvent(async () => {
        setAwaited(null)
        await showRestart()
    })
    useEffect(() => {
        if (!awaited || !awaitedMount || awaitedMount === 'pending') return
        if (awaitedMount === 'given-up') return setAwaited(null)

        let isHere = true
        void readServerState(uuid)
            .catch(() => undefined)
            .then(() => {
                if (isHere) void onCopied()
            })

        return () => {
            isHere = false
        }
    }, [uuid, awaited, awaitedMount])

    const refresh = () =>
        Promise.all([
            queryClient.invalidateQueries({ queryKey: mediaQueries.all(uuid) }),
            queryClient.invalidateQueries({
                queryKey: storageQueries.all(uuid),
            }),
            refreshServer(uuid),
        ])

    const mount = async (iso: ServerMedia) => {
        const outcome = { restart: false, state: 'mounted' }
        const name = isolate(iso.name)
        const send = async () => {
            try {
                outcome.state = await mountMedia(uuid, iso.uuid, {
                    restart: outcome.restart,
                })
                if (outcome.restart && outcome.state !== 'copying') {
                    // The console waits for the server then, rather than try
                    // the one that stops.
                    await readServerState(uuid).catch(() => undefined)
                }
            } catch (e) {
                // It can be mounted and only the restart refused.
                void refresh()

                throw e
            }
        }

        const canRestart =
            can('power.restart') &&
            can('power.start') &&
            !(server && mustStayOff(server))
        // Also ends a power action the panel still waits for, which would
        // refuse the restart.
        const state = canRestart
            ? await readServerState(uuid).catch(() => undefined)
            : undefined

        // A paused server refuses a restart until it's resumed.
        if (canRestart && state?.powerState !== 'paused') {
            const isOff = state?.powerState === 'stopped'
            const confirmed = await confirm({
                title: t`Mount ${name}?`,
                description: isOff
                    ? t`Mount and start starts the server from this ISO and opens the console.`
                    : t`Mount and restart starts the server from this ISO and opens the console. Anything on the server that isn't saved is lost.`,
                action: send,
                actionError: t`Couldn't mount the ISO`,
                // Three buttons don't fit next to each other on a phone.
                alertDialogFooter: {
                    className: 'max-sm:flex-col-reverse max-sm:items-stretch',
                },
                customActions: (onConfirm, onCancel) => (
                    <MountButtons
                        isOff={isOff}
                        onCancel={onCancel}
                        onMount={restart => {
                            outcome.restart = restart
                            onConfirm()
                        }}
                    />
                ),
            })

            if (!confirmed) return
        } else {
            await send()
        }

        const refreshed = refresh()

        // The row says that it's being copied, and what happens after that.
        if (outcome.state === 'copying') {
            await refreshed
            if (outcome.restart) setAwaited(iso.uuid)

            return
        }

        if (!outcome.restart) {
            toast.add({
                title: t`ISO mounted`,
                description:
                    outcome.state === 'at_restart'
                        ? t`Restart the server from the panel to use it.`
                        : undefined,
                type: 'success',
            })

            return
        }

        await showRestart()
    }

    const mountMutation = useMutation({
        mutationFn: mount,
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, t`Couldn't mount the ISO`),
                type: 'error',
            }),
    })

    const eject = useMutation({
        mutationFn: (media: Mounted & { isCopying?: boolean }) =>
            'uuid' in media
                ? unmountMedia(uuid, media.uuid)
                : ejectMedia(uuid, media.drive),
        onSuccess: async (_, { isCopying }) => {
            if (!isCopying) {
                toast.add({ title: t`ISO ejected`, type: 'success' })
            }
            await refresh()
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, t`Couldn't eject the ISO`),
                type: 'error',
            }),
    })

    return {
        mount: mountMutation.mutate,
        eject: eject.mutate,
        /** What is being ejected right now. */
        ejecting: eject.isPending ? eject.variables : null,
        canEject: can('settings.media'),
        /** The ISO whose restart opens the console if this page is still open. */
        opensConsoleFor: can('console.session') ? awaited : null,
    }
}

export default useMediaActions
