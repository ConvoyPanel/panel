import ServerImageMark from '@/features/servers/components/ServerImageMark.tsx'
import type { ServerStateData } from '@/features/servers/state/api.ts'
import { isolate } from '@/utils/bidi.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'

import { Button } from '@/components/ui/Button'
import { StatusDot } from '@/components/ui/Status'

type MissedStart = App.Data.Admin.Overview.MissedStartData

/** Why Proxmox didn't start it, short enough for a line it shares. */
export const missedStartReason = ({ cause, storage, error }: MissedStart) => {
    const name = isolate(storage ?? '')

    switch (cause) {
        case 'storage_offline':
            return t`Storage ${name} was offline`
        case 'start_failed':
            return isolate(error ?? '')
        case 'start_on_boot_off':
            return t`Start on boot is off`
        case 'unknown':
            return t`Proxmox didn't start it`
    }
}

interface Props {
    server: MissedStart
    /** Read once it has been told to start. */
    state: ServerStateData | undefined
    /** Told to start, and not known to be running or to have failed. */
    isStarting: boolean
    /** Why the start that was just asked for failed. */
    failure: string | null
    /** Absent for a role that can't start servers. */
    onStart?: () => void
}

const MissedStartRow = ({
    server,
    state,
    isStarting,
    failure,
    onStart,
}: Props) => {
    const name = isolate(server.name)
    const isRunning = state?.powerState === 'running'
    // Why it was off is over once it runs.
    const detail = isRunning ? null : (failure ?? missedStartReason(server))

    return (
        <li className={'flex min-w-0 items-center gap-3 py-2.5 pr-2.5 pl-3'}>
            <ServerImageMark image={server.image} />
            <span className={'flex min-w-0 flex-1 flex-col'}>
                <span className={'text-foreground truncate font-medium'}>
                    <bdi>{server.name}</bdi>
                </span>
                <span
                    className={
                        'text-hint text-muted-foreground line-clamp-2 wrap-anywhere'
                    }
                    title={detail ?? undefined}
                >
                    <bdi>{server.ownerName}</bdi>
                    {detail !== null && ` · ${detail}`}
                </span>
            </span>
            {isRunning ? (
                <span
                    className={
                        'text-muted-foreground flex h-7 shrink-0 items-center gap-1.5 pr-1'
                    }
                    role={'status'}
                >
                    <StatusDot tone={'success'} />
                    <Trans>Running</Trans>
                </span>
            ) : (
                onStart && (
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        loading={isStarting}
                        aria-label={t`Start ${name}`}
                        onClick={onStart}
                    >
                        <Trans>Start</Trans>
                    </Button>
                )
            )}
        </li>
    )
}

export default MissedStartRow
