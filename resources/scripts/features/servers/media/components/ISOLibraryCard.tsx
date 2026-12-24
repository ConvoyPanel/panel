import {
    type ServerMedia,
    mediaQueries,
    mountMedia,
    unmountMedia,
    useMedia,
} from '@/features/servers/media/api.ts'
import { storageQueries } from '@/features/servers/storage/api.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconDisc } from '@tabler/icons-react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import byteSize from 'byte-size'

import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import {
    Item,
    ItemActions,
    ItemContent,
    ItemDescription,
    ItemMedia,
    ItemTitle,
    OverflowItemGroup,
} from '@/components/ui/Item'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

interface Props {
    uuid: string
}

const ISORow = ({ uuid, iso }: { uuid: string; iso: ServerMedia }) => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const size = byteSize(iso.size, { units: 'iec', precision: 1 })
    const isTaken = iso.mounted || iso.state === 'copying'
    const reason = iso.error

    const refresh = () => {
        queryClient.invalidateQueries({ queryKey: mediaQueries.all(uuid) })
        queryClient.invalidateQueries({ queryKey: storageQueries.all(uuid) })
    }

    const { mutate: mount, isPending: isMounting } = useMutation({
        mutationFn: () => mountMedia(uuid, iso.uuid),
        onSuccess: state => {
            refresh()
            // The row says that it's being copied.
            if (state === 'copying') return

            toast.add({
                title: t`ISO mounted`,
                description:
                    state === 'at_restart'
                        ? t`Restart the server from the panel to use it.`
                        : undefined,
                type: 'success',
            })
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, t`Couldn't mount the ISO`),
                type: 'error',
            }),
    })

    const { mutate: unmount, isPending: isUnmounting } = useMutation({
        mutationFn: () => unmountMedia(uuid, iso.uuid),
        onSuccess: () => {
            refresh()
            if (iso.mounted) {
                toast.add({ title: t`ISO unmounted`, type: 'success' })
            }
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, t`Couldn't unmount the ISO`),
                type: 'error',
            }),
    })

    return (
        <Item variant={'muted'} size={'sm'}>
            <ItemMedia variant={'icon'}>
                <IconDisc />
            </ItemMedia>
            <ItemContent className={'overflow-x-hidden'}>
                <ItemTitle className={'truncate'}>
                    {iso.name}
                    {iso.mounted && (
                        <Badge variant={'secondary'}>
                            {iso.state === 'at_restart' ? (
                                <Trans>Mounted at the next restart</Trans>
                            ) : (
                                <Trans>Mounted</Trans>
                            )}
                        </Badge>
                    )}
                </ItemTitle>
                <ItemDescription>
                    {iso.state === 'copying' ? (
                        <Trans>
                            Copying to the server’s node. It’s mounted when
                            that’s done.
                        </Trans>
                    ) : iso.state === 'failed' ? (
                        <span className={'text-danger-text'}>
                            <Trans>
                                Couldn’t copy it to the server’s node.
                            </Trans>{' '}
                            {reason}
                        </span>
                    ) : (
                        `${size.value} ${size.unit}`
                    )}
                </ItemDescription>
            </ItemContent>
            <ItemActions>
                <Button
                    variant={isTaken ? 'outline' : 'default'}
                    loading={isMounting || isUnmounting}
                    onClick={() => (isTaken ? unmount() : mount())}
                >
                    {iso.state === 'copying'
                        ? t`Cancel`
                        : iso.mounted
                          ? t`Unmount`
                          : t`Mount`}
                </Button>
            </ItemActions>
        </Item>
    )
}

const ISOLibraryCard = ({ uuid }: Props) => {
    const { t } = useLingui()
    const { data: media, isLoading, isError, error, refetch } = useMedia(uuid)

    return (
        // No title row: the page heading already says "ISO library", and the
        // card is the whole library.
        <Card>
            <CardContent>
                {isError && !media ? (
                    <CollectionErrorState error={error} onRetry={refetch} />
                ) : isLoading || !media ? (
                    <Skeleton className={'h-32 w-full'} />
                ) : media.length > 0 ? (
                    <OverflowItemGroup
                        max={4}
                        title={t`ISO library`}
                        rows={media.map(iso => (
                            <ISORow key={iso.uuid} uuid={uuid} iso={iso} />
                        ))}
                    />
                ) : (
                    <SimpleEmptyState
                        icon={IconDisc}
                        illustration={'disc'}
                        title={t`No media available`}
                        description={t`This server’s node has no ISO images available.`}
                    />
                )}
            </CardContent>
        </Card>
    )
}

export default ISOLibraryCard
