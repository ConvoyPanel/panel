import { useAddresses, useServer } from '@/features/servers/detail/api.ts'
import { usePortForwards } from '@/features/servers/port-forwards/api.ts'
import {
    type ServerHostKey,
    knownHostsAddresses,
    knownHostsLines,
    useServerHostKeys,
} from '@/features/servers/security/api.ts'
import useClipboard from '@/hooks/use-clipboard.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCheck, IconCopy, IconRefresh } from '@tabler/icons-react'
import { formatDistanceToNow } from 'date-fns'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import { CardTable, CardTableColumn } from '@/components/ui/CardTable'
import CopyValue from '@/components/ui/CopyValue.tsx'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'

type Failure = App.Enums.Server.HostKeyReadFailure

const typeLabels: Record<App.Enums.Server.HostKeyType, string> = {
    ed25519: 'ED25519',
    ecdsa: 'ECDSA',
    rsa: 'RSA',
}

/** Leads the footer when the keys shown are from an earlier read. */
const staleReasons: Record<Failure, MessageDescriptor> = {
    server_stopped: msg`Server is off`,
    agent_unavailable: msg`Guest agent not answering`,
    file_reads_blocked: msg`Guest agent blocks file reads`,
}

/** Nothing read yet, by what stood in the way; `none` is a read that found no keys. */
const emptyStates: Record<
    Failure | 'none',
    { title: MessageDescriptor; description: MessageDescriptor }
> = {
    server_stopped: {
        title: msg`Host keys not fetched yet`,
        description: msg`Start the server, then try again.`,
    },
    agent_unavailable: {
        title: msg`Host keys not fetched yet`,
        description: msg`Start qemu-guest-agent inside the server, then try again.`,
    },
    file_reads_blocked: {
        title: msg`The guest agent blocks file reads`,
        description: msg`Allow guest-file-open, guest-file-read and guest-file-close in /etc/sysconfig/qemu-ga, then restart the agent.`,
    },
    none: {
        title: msg`No host keys found`,
        description: msg`Install and start an SSH server on this server.`,
    },
}

const fetchedLabel = (fetchedAt: string): string => {
    const date = new Date(fetchedAt)

    if (Date.now() - date.getTime() < 60_000) return t`Fetched just now`

    const when = formatDistanceToNow(date, { addSuffix: true })

    return t`Fetched ${when}`
}

const columns: CardTableColumn<ServerHostKey>[] = [
    {
        key: 'type',
        className: 'whitespace-nowrap',
        cell: ({ type, bits }) => (
            <span className={'flex items-baseline gap-2'}>
                <span className={'text-foreground font-medium'}>
                    {typeLabels[type]}
                </span>
                <span className={'text-muted-foreground text-hint'}>
                    <Trans>{bits} bits</Trans>
                </span>
            </span>
        ),
    },
    {
        key: 'fingerprint',
        header: <Trans>SHA256 fingerprint</Trans>,
        fill: true,
        cell: key => {
            const type = typeLabels[key.type]

            return (
                // Wraps rather than scrolls on a phone: it is read, not skimmed.
                <CopyValue
                    label={t`${type} fingerprint`}
                    value={key.fingerprint}
                    className={'text-foreground text-hint font-mono break-all'}
                />
            )
        },
    },
]

interface Props {
    uuid: string
}

/**
 * The guest's SSH host keys, for checking the fingerprint `ssh` asks about on the first
 * connection. Read through the guest agent, so they don't come over the network that check
 * is guarding.
 */
const HostKeysCard = ({ uuid }: Props) => {
    const { i18n } = useLingui()
    const { data, isLoading, isError, error, isFetching, refetch } =
        useServerHostKeys(uuid)
    const { data: addresses } = useAddresses(uuid)
    const { data: server } = useServer(uuid)
    const { data: portForwards, isLoading: isLoadingForwards } =
        usePortForwards(uuid, !!server?.permissions.includes('firewall.read'))
    const { copy, copied } = useClipboard()

    const hosts = knownHostsAddresses(
        addresses?.map(address => address.ip) ?? [],
        portForwards
    )

    if (isError && !data) {
        return (
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Host keys</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <CollectionErrorState error={error} onRetry={refetch} />
                </CardContent>
            </Card>
        )
    }

    if (isLoading || !data) {
        return (
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Host keys</Trans>
                    </CardTitle>
                </CardHeader>
                {/* One row per key type, so the card holds still on load. */}
                <CardContent variant={'rows'}>
                    {Array.from({ length: 3 }).map((_, index) => (
                        <CardRow
                            key={index}
                            className={'min-h-12 justify-start gap-14'}
                        >
                            <Skeleton className={'h-4 w-20'} />
                            <Skeleton className={'h-4 w-80'} />
                        </CardRow>
                    ))}
                </CardContent>
            </Card>
        )
    }

    if (data.keys.length === 0) {
        const empty = emptyStates[data.failure ?? 'none']

        return (
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Host keys</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <SimpleEmptyState
                        illustration={
                            data.failure === 'file_reads_blocked'
                                ? 'alert'
                                : 'key'
                        }
                        title={i18n._(empty.title)}
                        description={i18n._(empty.description)}
                        action={
                            <Button
                                variant={'outline'}
                                onClick={() => refetch()}
                                loading={isFetching}
                            >
                                <Trans>Try again</Trans>
                            </Button>
                        }
                    />
                </CardContent>
            </Card>
        )
    }

    const status = [
        data.failure && i18n._(staleReasons[data.failure]),
        data.fetchedAt && fetchedLabel(data.fetchedAt),
    ]
        .filter(Boolean)
        .join(' · ')

    return (
        <Card>
            <CardTable
                title={t`Host keys`}
                caption={t`SSH host keys of this server`}
                rows={data.keys}
                rowKey={key => key.type}
                columns={columns}
            />
            <CardFooter>
                <span>{status}</span>
                <div className={'flex items-center gap-2'}>
                    <Button
                        variant={'outline'}
                        size={'icon-sm'}
                        aria-label={t`Refresh host keys`}
                        icon={<IconRefresh />}
                        loading={isFetching}
                        onClick={() => refetch()}
                    />
                    <Button
                        variant={'outline'}
                        disabled={hosts.length === 0 || isLoadingForwards}
                        onClick={() => copy(knownHostsLines(hosts, data.keys))}
                    >
                        {copied ? <IconCheck /> : <IconCopy />}
                        <Trans>Copy known_hosts lines</Trans>
                    </Button>
                </div>
            </CardFooter>
        </Card>
    )
}

export default HostKeysCard
