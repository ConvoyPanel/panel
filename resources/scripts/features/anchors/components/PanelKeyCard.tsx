import { usePanelKey } from '@/features/anchors/api.ts'
import CommandBlock from '@/features/anchors/components/CommandBlock.tsx'
import type { PanelKeyInstallation } from '@/features/anchors/types.ts'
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

const names = (installations: PanelKeyInstallation[]) => {
    const shown = installations.slice(0, MAX_NAMES).map(item => item.name)
    const more = installations.length - shown.length

    return more > 0 ? `${shown.join(', ')} and ${more} more` : shown.join(', ')
}

/**
 * The key enrollment commands pin, and which nodes and relays have pinned it.
 * The key is changed with `convoy panel-key` on the panel's host, so there is
 * nothing to press here.
 */
const PanelKeyCard = () => {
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

    return (
        <Card>
            <CardHeader>
                <CardTitle>Panel key</CardTitle>
            </CardHeader>
            <CardContent variant={'field'}>
                <CommandBlock
                    command={data.fingerprint}
                    label={'fingerprint'}
                />
                {data.checkPanelKey && (
                    <p className={'text-hint text-muted-foreground mt-2'}>
                        This page didn’t come over a CA-verified connection.
                        Check the fingerprint against{' '}
                        <code className={'font-mono'}>convoy panel-key</code> on
                        the panel’s host.
                    </p>
                )}
            </CardContent>
            <CardContent variant={'rows'} as={'dl'}>
                {data.previousFingerprint && (
                    <CardDetail
                        label={'Old key'}
                        valueClassName={'font-mono font-normal break-all'}
                    >
                        {data.previousFingerprint}
                    </CardDetail>
                )}
                {data.rotationStartedAt && (
                    <CardDetail label={'Rotation started'}>
                        {format(new Date(data.rotationStartedAt), 'PPp')}
                    </CardDetail>
                )}
                <CardDetail
                    label={rotating ? 'Moved to the new key' : 'On this key'}
                >
                    {onKey.length} of {all.length}
                </CardDetail>
                {waiting.length > 0 && (
                    <CardDetail
                        label={'Still on the old key'}
                        valueClassName={'font-normal'}
                    >
                        {names(waiting)}
                    </CardDetail>
                )}
                <CardDetail
                    label={'No key pinned'}
                    valueClassName={'font-normal'}
                >
                    {unpinned.length > 0 ? names(unpinned) : 'None'}
                </CardDetail>
                {retired.length > 0 && (
                    <CardDetail
                        label={'On a retired key'}
                        valueClassName={'text-danger-text font-normal'}
                    >
                        {names(retired)}
                    </CardDetail>
                )}
                {notVerified.length > 0 && (
                    <CardDetail
                        label={'Certificate not CA-verified'}
                        valueClassName={'font-normal'}
                    >
                        {names(notVerified)}
                    </CardDetail>
                )}
            </CardContent>
            <CardFooter>
                <span>
                    Rotate or replace it with{' '}
                    <code className={'font-mono'}>convoy panel-key</code> on the
                    panel’s host.
                </span>
            </CardFooter>
        </Card>
    )
}

export default PanelKeyCard
