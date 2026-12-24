import {
    type MountedMedia,
    ejectMedia,
    mediaQueries,
    useMountedMedia,
} from '@/features/servers/media/api.ts'
import { formatBytes, storageQueries } from '@/features/servers/storage/api.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconDisc } from '@tabler/icons-react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'

import { Button } from '@/components/ui/Button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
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
} from '@/components/ui/Item'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

interface Props {
    uuid: string
}

const MountedISO = ({ uuid, media }: { uuid: string; media: MountedMedia }) => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const size = media.size > 0 ? formatBytes(media.size) : null

    const { mutate: eject, isPending } = useMutation({
        mutationFn: () => ejectMedia(uuid, media.drive),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: mediaQueries.all(uuid) })
            queryClient.invalidateQueries({
                queryKey: storageQueries.all(uuid),
            })
            toast.add({ title: t`ISO ejected`, type: 'success' })
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, t`Couldn't eject the ISO`),
                type: 'error',
            }),
    })

    return (
        <Item variant={'muted'} size={'sm'}>
            <ItemMedia variant={'icon'}>
                <IconDisc />
            </ItemMedia>
            <ItemContent className={'overflow-x-hidden'}>
                <ItemTitle className={'truncate'}>{media.name}</ItemTitle>
                <ItemDescription>
                    {media.state === 'at_restart' ? (
                        <Trans>
                            The server gets it when it’s restarted from the
                            panel.
                        </Trans>
                    ) : (
                        size
                    )}
                </ItemDescription>
            </ItemContent>
            <ItemActions>
                <Button
                    variant={'outline'}
                    loading={isPending}
                    onClick={() => eject()}
                >
                    <Trans>Eject</Trans>
                </Button>
            </ItemActions>
        </Item>
    )
}

/**
 * What is in the server's optical drives, on the page that lists the drives.
 *
 * The ISO library stays the place to browse and pick an image; this is the
 * other half of that story — the mounts themselves, next to the boot order
 * that decides whether the server tries them.
 */
const AttachedMediaCard = ({ uuid }: Props) => {
    const { t } = useLingui()
    const {
        data: media,
        isLoading,
        isError,
        error,
        refetch,
    } = useMountedMedia(uuid)

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Attached media</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent className={'flex-1'}>
                {isError && !media ? (
                    <CollectionErrorState error={error} onRetry={refetch} />
                ) : isLoading || !media ? (
                    <Skeleton className={'h-20 w-full'} />
                ) : media.length > 0 ? (
                    <div className={'flex flex-col gap-3'}>
                        {media.map(iso => (
                            <MountedISO
                                key={iso.drive}
                                uuid={uuid}
                                media={iso}
                            />
                        ))}
                        <p className={'text-muted-foreground text-xs'}>
                            <Trans>
                                To start from an ISO, move its drive above the
                                disk, save, and restart the server.
                            </Trans>
                        </p>
                    </div>
                ) : (
                    <SimpleEmptyState
                        icon={IconDisc}
                        illustration={'disc'}
                        title={t`Drive is empty`}
                        description={t`Mount an image to install an operating system or boot a rescue environment.`}
                        action={
                            <Button variant={'outline'} asChild>
                                <Link
                                    to={'/servers/$serverUuid/iso-library'}
                                    params={{ serverUuid: uuid }}
                                >
                                    <Trans>Browse ISO library</Trans>
                                </Link>
                            </Button>
                        }
                    />
                )}
            </CardContent>
        </Card>
    )
}

export default AttachedMediaCard
