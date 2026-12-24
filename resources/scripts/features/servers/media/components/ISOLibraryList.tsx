import ServerNotices from '@/features/servers/components/client/Status/ServerNotices.tsx'
import { type ServerMedia, useMedia } from '@/features/servers/media/api.ts'
import useMediaActions from '@/features/servers/media/use-media-actions.tsx'
import { formatBytes } from '@/features/servers/storage/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useState } from 'react'

import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import { SearchInput } from '@/components/ui/Input'
import ListPage from '@/components/ui/ListPage'
import { PageToolbar } from '@/components/ui/PageToolbar'

/** A list this short is read, not searched. */
const SEARCH_FROM = 9

interface Props {
    uuid: string
}

const MountStatus = ({ iso }: { iso: ServerMedia }) => {
    if (iso.state === 'mounted') {
        return (
            <Badge variant={'success'} className={'shrink-0'}>
                <Trans>Mounted</Trans>
            </Badge>
        )
    }

    if (iso.state === 'at_restart') {
        return (
            <Badge variant={'neutral'} className={'shrink-0'}>
                <Trans>Mounted at the next restart</Trans>
            </Badge>
        )
    }

    return null
}

/** What became of a mount that has to wait for the server's node. */
const CopyStatus = ({
    iso,
    opensConsole,
}: {
    iso: ServerMedia
    opensConsole: boolean
}) => {
    const restart = opensConsole ? (
        <Trans>
            Copying to the server's node. The server restarts from it when
            that's done. Stay on this page and the console opens then.
        </Trans>
    ) : (
        <Trans>
            Copying to the server's node. The server restarts from it when
            that's done.
        </Trans>
    )

    if (iso.state === 'copying') {
        return (
            <span className={'text-hint text-muted-foreground'}>
                {iso.isRestartPending ? (
                    restart
                ) : (
                    <Trans>
                        Copying to the server's node. It's mounted when that's
                        done.
                    </Trans>
                )}
            </span>
        )
    }

    if (iso.state === 'failed') {
        return (
            <span className={'text-hint text-danger-text'}>
                {iso.error ? (
                    <>
                        <Trans>Couldn't mount it.</Trans> {iso.error}
                    </>
                ) : (
                    <Trans>Couldn't copy it to the server's node.</Trans>
                )}
            </span>
        )
    }

    return null
}

/** The ISO library: every ISO this server can mount, the mounted ones first, then by name. */
const ISOLibraryList = ({ uuid }: Props) => {
    const { t } = useLingui()
    const { data: media, isError, error, refetch } = useMedia(uuid)
    const { mount, eject, ejecting, opensConsoleFor } = useMediaActions(uuid)
    const [search, setSearch] = useState('')

    const query = search.trim().toLowerCase()
    const rows = media
        ?.filter(iso => iso.name.toLowerCase().includes(query))
        .sort(
            (a, b) =>
                Number(b.mounted) - Number(a.mounted) ||
                a.name.localeCompare(b.name, undefined, { numeric: true })
        )

    const columns: CardTableColumn<ServerMedia>[] = [
        {
            key: 'name',
            header: t`Name`,
            fill: true,
            // `max-w-0` lets the name truncate instead of widening the table.
            className: 'max-w-0',
            cell: iso => (
                <span className={'flex min-w-0 flex-col py-0.5'}>
                    <span
                        className={
                            'flex min-w-0 items-center gap-2 max-sm:flex-wrap max-sm:gap-y-1'
                        }
                    >
                        <span className={'truncate font-medium'}>
                            {iso.name}
                        </span>
                        <MountStatus iso={iso} />
                    </span>
                    {/* On a phone the size is the row's second line. */}
                    {!!iso.size && (
                        <span
                            className={
                                'text-hint text-muted-foreground tabular-nums sm:hidden'
                            }
                        >
                            {formatBytes(iso.size)}
                        </span>
                    )}
                    <CopyStatus
                        iso={iso}
                        opensConsole={opensConsoleFor === iso.uuid}
                    />
                </span>
            ),
        },
        {
            key: 'size',
            header: t`Size`,
            align: 'right',
            className:
                'text-muted-foreground pr-4 whitespace-nowrap tabular-nums max-sm:hidden',
            headerClassName: 'pr-4 max-sm:hidden',
            cell: iso =>
                iso.size ? formatBytes(iso.size) : <Trans>Unknown</Trans>,
        },
        {
            key: 'action',
            align: 'right',
            cell: iso => {
                const isCopying = iso.state === 'copying'
                const isTaken = iso.mounted || isCopying

                return (
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        // One width for every word, so the column has straight
                        // edges.
                        className={'-mr-1.5 min-w-[68px]'}
                        loading={
                            !!ejecting &&
                            'uuid' in ejecting &&
                            ejecting.uuid === iso.uuid
                        }
                        onClick={() =>
                            isTaken
                                ? eject({ uuid: iso.uuid, isCopying })
                                : mount(iso)
                        }
                    >
                        {isCopying
                            ? t`Cancel`
                            : iso.mounted
                              ? t`Eject`
                              : t`Mount`}
                    </Button>
                )
            },
        },
    ]

    return (
        <ListPage
            title={<Trans>ISO library</Trans>}
            count={media?.length}
            isLoading={!media && !isError}
            empty={{
                illustration: 'disc',
                title: t`No ISOs`,
                description: t`Your provider hasn't added any yet.`,
            }}
            notices={<ServerNotices />}
        >
            {(media?.length ?? 0) >= SEARCH_FROM && (
                <PageToolbar>
                    <SearchInput
                        value={search}
                        onChange={e => setSearch(e.target.value)}
                        placeholder={t`Search ISOs`}
                        className={'w-full sm:w-[260px]'}
                    />
                </PageToolbar>
            )}
            <Card>
                {isError && !media ? (
                    <CardContent>
                        <CollectionErrorState error={error} onRetry={refetch} />
                    </CardContent>
                ) : (
                    <CardTable
                        caption={t`ISO library`}
                        // One column is left on a phone, and needs no label.
                        className={'max-sm:[&_thead]:hidden'}
                        rows={rows}
                        rowKey={iso => iso.uuid}
                        columns={columns}
                        filter={query}
                        empty={
                            <SimpleEmptyState
                                illustration={'search'}
                                title={t`No ISOs match`}
                            />
                        }
                    />
                )}
            </Card>
        </ListPage>
    )
}

export default ISOLibraryList
