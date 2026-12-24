import {
    cancelReinstall,
    serverQueries,
} from '@/features/servers/detail/api.ts'
import { type Deployment, DeploymentType } from '@/features/servers/types'
import type { Server } from '@/types/server'
import { getApiErrorMessage } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState } from 'react'

import { Button } from '@/components/ui/Button'
import { toast } from '@/components/ui/Toast'

/** An image that's already on the node takes less, and then there is nothing to wait for. */
const SHOWN_AFTER_MS = 3_000

interface Props {
    server: Server
    deployment: Deployment | null | undefined
    /** Reads whatever else shows the server. */
    onSettled?: () => void
}

/**
 * What a rebuild that waits for its image has done to the server so far, which
 * is nothing, and the way out of it. Shown to anyone who sees the progress; only
 * someone who may rebuild can cancel.
 */
const RebuildCancellation = ({ server, deployment, onSettled }: Props) => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const canCancel = server.permissions.includes('settings.reinstall')

    const isCancelable =
        deployment?.type === DeploymentType.Reinstall && deployment.isCancelable
    const requestedAt = deployment?.requestedAt.getTime() ?? 0
    const [isShown, setIsShown] = useState(false)

    useEffect(() => {
        if (!isCancelable) return

        const timer = setTimeout(
            () => setIsShown(true),
            Math.max(0, requestedAt + SHOWN_AFTER_MS - Date.now())
        )

        return () => clearTimeout(timer)
    }, [isCancelable, requestedAt])

    const cancellation = useMutation({
        mutationFn: () => cancelReinstall(server.uuid),
        onSuccess: () =>
            toast.add({
                title: t`Rebuild canceled`,
                description: t`The server wasn't changed.`,
                type: 'success',
            }),
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, t`Couldn't cancel the rebuild`),
                type: 'error',
            }),
        onSettled: async () => {
            await queryClient.invalidateQueries({
                queryKey: serverQueries.all(server.uuid),
            })
            onSettled?.()
        },
    })

    if (!isCancelable || !isShown) return null

    return (
        <div
            className={
                'flex flex-wrap items-center justify-between gap-3 border-t pt-3'
            }
        >
            <p className={'text-muted-foreground text-sm'}>
                <Trans>
                    Nothing has been erased yet. The old system keeps working
                    until the download is done.
                </Trans>
            </p>
            {canCancel && (
                <Button
                    variant={'outline'}
                    size={'sm'}
                    loading={cancellation.isPending}
                    onClick={() => cancellation.mutate()}
                >
                    <Trans>Cancel rebuild</Trans>
                </Button>
            )}
        </div>
    )
}

export default RebuildCancellation
