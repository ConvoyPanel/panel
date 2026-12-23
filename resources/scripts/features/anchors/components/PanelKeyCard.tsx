import { usePanelKey } from '@/features/anchors/api.ts'
import CommandBlock from '@/features/anchors/components/CommandBlock.tsx'
import type { PanelKeyInstallation } from '@/features/anchors/types.ts'
import { listSeparator } from '@/utils/list.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { format } from 'date-fns'

import {
    Card,
    CardContent,
    CardDetail,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import Skeleton from '@/components/ui/Skeleton.tsx'

/** Names listed in a row before the rest become a count. */
const MAX_NAMES = 5

/** How many, and under it which. */
const Installations = ({ items }: { items: PanelKeyInstallation[] }) => {
    if (items.length === 0) return <Trans>None</Trans>

    const names = items
        .slice(0, MAX_NAMES)
        .map(item => item.name)
        .join(listSeparator())
    const more = items.length - MAX_NAMES

    return (
        <span className={'flex flex-col items-end'}>
            <span>{items.length}</span>
            <span className={'text-hint text-muted-foreground font-normal'}>
                {more > 0 ? (
                    <Trans>
                        {names} and {more} more
                    </Trans>
                ) : (
                    names
                )}
            </span>
        </span>
    )
}

/**
 * The key enrollment commands pin, and which nodes and relays have pinned it.
 * The key is changed with `convoy panel-key` on the panel's host, so there is
 * nothing to press here.
 */
const PanelKeyCard = () => {
    const { t } = useLingui()
    const { data, isLoading } = usePanelKey()

    if (isLoading || !data) {
        return <Skeleton className={'rounded-tray h-48'} />
    }

    const all = data.installations
    const onKey = all.filter(item => item.keyStatus === 'pinned')
    const waiting = all.filter(item => item.keyStatus === 'previous')
    const unpinned = all.filter(item => item.keyStatus === 'none')
    const retired = all.filter(item => item.keyStatus === 'retired')
    const notVerified = all.filter(item => item.tlsMode === 'pinned')
    const rotating = data.previousFingerprint !== null
    const onKeyCount = onKey.length
    const total = all.length

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Panel key</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent variant={'field'}>
                <CommandBlock
                    command={data.fingerprint}
                    label={t`fingerprint`}
                />
                {data.checkPanelKey && (
                    <p className={'text-hint text-muted-foreground mt-2'}>
                        <Trans>
                            This page didn’t come over a CA-verified connection.
                            Check the fingerprint against{' '}
                            <code className={'font-mono'}>
                                convoy panel-key
                            </code>{' '}
                            on the panel’s host.
                        </Trans>
                    </p>
                )}
            </CardContent>
            <CardContent variant={'rows'} as={'dl'}>
                {data.previousFingerprint && (
                    <CardDetail
                        label={t`Old key`}
                        valueClassName={'font-mono font-normal break-all'}
                    >
                        {data.previousFingerprint}
                    </CardDetail>
                )}
                {data.rotationStartedAt && (
                    <CardDetail label={t`Rotation started`}>
                        {format(new Date(data.rotationStartedAt), 'PPp')}
                    </CardDetail>
                )}
                <CardDetail
                    label={rotating ? t`Moved to the new key` : t`On this key`}
                >
                    <Trans>
                        {onKeyCount} of {total}
                    </Trans>
                </CardDetail>
                {waiting.length > 0 && (
                    <CardDetail label={t`Still on the old key`}>
                        <Installations items={waiting} />
                    </CardDetail>
                )}
                <CardDetail label={t`No key pinned`}>
                    <Installations items={unpinned} />
                </CardDetail>
                {retired.length > 0 && (
                    <CardDetail
                        label={t`On a retired key`}
                        valueClassName={'text-danger-text'}
                    >
                        <Installations items={retired} />
                    </CardDetail>
                )}
                {notVerified.length > 0 && (
                    <CardDetail label={t`Certificate not CA-verified`}>
                        <Installations items={notVerified} />
                    </CardDetail>
                )}
            </CardContent>
            <CardFooter>
                <span>
                    <Trans>
                        Rotate or replace it with{' '}
                        <code className={'font-mono'}>convoy panel-key</code> on
                        the panel’s host.
                    </Trans>
                </span>
            </CardFooter>
        </Card>
    )
}

export default PanelKeyCard
