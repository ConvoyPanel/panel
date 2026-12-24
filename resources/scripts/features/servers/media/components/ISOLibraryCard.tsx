import {
    type ServerMedia,
    mediaQueries,
    mountMedia,
    unmountMedia,
    useMedia,
} from '@/features/servers/media/api.ts'
import { getApiErrorReason } from '@/utils/http.ts'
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

const ISOLibraryCard = ({ uuid }: Props) => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const { data: media, isLoading, isError, error, refetch } = useMedia(uuid)

    const { mutate: toggle, isPending } = useMutation({
        mutationFn: (iso: ServerMedia) =>
            iso.mounted
                ? unmountMedia(uuid, iso.uuid)
                : mountMedia(uuid, iso.uuid),
        onSuccess: (_, iso) => {
            queryClient.invalidateQueries({ queryKey: mediaQueries.all(uuid) })
            toast.add({
                title: iso.mounted ? t`ISO unmounted` : t`ISO mounted`,
                type: 'success',
            })
        },
        onError: (_, iso) =>
            toast.add({
                title: iso.mounted
                    ? t`Couldn't unmount the ISO`
                    : t`Couldn't mount the ISO`,
                description: getApiErrorReason(_),
                type: 'error',
            }),
    })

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
                        rows={media.map(iso => {
                            const size = byteSize(iso.size, {
                                units: 'iec',
                                precision: 1,
                            })
                            return (
                                <Item
                                    key={iso.uuid}
                                    variant={'muted'}
                                    size={'sm'}
                                >
                                    <ItemMedia variant={'icon'}>
                                        <IconDisc />
                                    </ItemMedia>
                                    <ItemContent
                                        className={'overflow-x-hidden'}
                                    >
                                        <ItemTitle className={'truncate'}>
                                            {iso.name}
                                            {iso.mounted && (
                                                <Badge variant={'secondary'}>
                                                    <Trans>Mounted</Trans>
                                                </Badge>
                                            )}
                                        </ItemTitle>
                                        <ItemDescription>
                                            {size.value} {size.unit}
                                        </ItemDescription>
                                    </ItemContent>
                                    <ItemActions>
                                        <Button
                                            variant={
                                                iso.mounted
                                                    ? 'outline'
                                                    : 'default'
                                            }
                                            disabled={isPending}
                                            onClick={() => toggle(iso)}
                                        >
                                            {iso.mounted
                                                ? t`Unmount`
                                                : t`Mount`}
                                        </Button>
                                    </ItemActions>
                                </Item>
                            )
                        })}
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
