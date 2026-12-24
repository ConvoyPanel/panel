import {
    type OAuthConnection,
    oauthConnectionQueries,
    unlinkOAuthConnection,
    useOAuthConnections,
} from '@/features/account/oauth/api.ts'
import { useIdentityConfirmed } from '@/features/auth/identity/api.ts'
import { oauthProviders, oauthRedirectUrl } from '@/features/auth/oauth.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import {
    type Icon,
    IconBrandGithub,
    IconBrandGitlab,
    IconBrandGoogle,
    IconPlugConnected,
} from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { useEffect, useState } from 'react'

import { leaveTo } from '@/lib/overlay-back.ts'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import AuthDialog from '@/components/ui/Dialog/AuthDialog.tsx'
import ConfirmWithAuthDialog from '@/components/ui/Dialog/ConfirmWithAuthDialog.tsx'
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

const ICONS: Record<string, Icon> = {
    google: IconBrandGoogle,
    github: IconBrandGithub,
    gitlab: IconBrandGitlab,
}

/** Leaves for the provider. Linking is a full-page redirect flow. */
const startLink = (providerId: string) => {
    void leaveTo(oauthRedirectUrl(providerId))
}

const OAuthConnectionsCard = () => {
    const { t } = useLingui()
    const providers = oauthProviders()
    const mutate = useQueryMutator<OAuthConnection[]>(
        oauthConnectionQueries.all()
    )

    const {
        data: connections,
        isLoading,
        isError,
        refetch,
    } = useOAuthConnections()

    // Connecting and disconnecting both need a confirmed identity, like any
    // other credential. The server refuses to start a link without one.
    const identityConfirmed = useIdentityConfirmed()
    const [connecting, setConnecting] = useState<string | null>(null)
    const [disconnecting, setDisconnecting] = useState<OAuthConnection | null>(
        null
    )

    // Leaves as soon as identity is confirmed: at once if it already is, or
    // once <AuthDialog> below has confirmed it and closed itself.
    useEffect(() => {
        if (connecting && identityConfirmed) startLink(connecting)
    }, [connecting, identityConfirmed])

    const { mutateAsync: unlink } = useMutation({
        mutationFn: (connection: OAuthConnection) =>
            unlinkOAuthConnection(connection.id),
        onSuccess: (_, connection) => {
            mutate(list => list?.filter(c => c.id !== connection.id))
            const name = isolate(connection.label)
            toast.add({
                title: t`Disconnected ${name}`,
                type: 'success',
            })
        },
        onError: e =>
            toast.add({
                title: t`Couldn't disconnect the account`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    // No providers configured on this install: don't render an empty card.
    if (providers.length === 0) {
        return null
    }

    const connectionFor = (providerId: string): OAuthConnection | undefined =>
        connections?.find(c => c.provider === providerId)

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Connected accounts</Trans>
                </CardTitle>
            </CardHeader>
            {isError && !connections ? (
                <CardContent>
                    <CollectionErrorState onRetry={refetch} />
                </CardContent>
            ) : (
                <CardContent variant={'rows'}>
                    {providers.map(provider => {
                        const ProviderIcon =
                            ICONS[provider.id] ?? IconPlugConnected
                        const connection = connectionFor(provider.id)

                        return (
                            <CardRow key={provider.id}>
                                <span
                                    className={
                                        'flex min-w-0 items-center gap-3'
                                    }
                                >
                                    <span
                                        aria-hidden
                                        className={
                                            'bg-hover text-muted-foreground grid size-6 shrink-0 place-items-center rounded-[5px]'
                                        }
                                    >
                                        <ProviderIcon
                                            className={'size-4'}
                                            stroke={1.75}
                                        />
                                    </span>
                                    <span className={'flex min-w-0 flex-col'}>
                                        <span
                                            className={
                                                'text-foreground font-medium'
                                            }
                                        >
                                            {provider.label}
                                        </span>
                                        {connection?.email && (
                                            <span
                                                className={
                                                    'text-hint text-muted-foreground truncate'
                                                }
                                            >
                                                {connection.email}
                                            </span>
                                        )}
                                    </span>
                                </span>
                                {isLoading || !connections ? (
                                    <Skeleton className={'h-7 w-24'} />
                                ) : connection ? (
                                    <Button
                                        variant={'destructiveOutline'}
                                        size={'sm'}
                                        onClick={() =>
                                            setDisconnecting(connection)
                                        }
                                    >
                                        <Trans>Disconnect</Trans>
                                    </Button>
                                ) : (
                                    <Button
                                        variant={'outline'}
                                        size={'sm'}
                                        loading={connecting === provider.id}
                                        onClick={() =>
                                            setConnecting(provider.id)
                                        }
                                    >
                                        <Trans>Connect</Trans>
                                    </Button>
                                )}
                            </CardRow>
                        )
                    })}
                </CardContent>
            )}

            {/* Mounted only while a connect is waiting on it: <AuthDialog>
                opens itself whenever identity is unconfirmed, and stays shut
                when it already is. */}
            {connecting !== null && (
                <AuthDialog onCancel={() => setConnecting(null)} />
            )}
            <ConfirmWithAuthDialog
                subject={disconnecting}
                onClose={() => setDisconnecting(null)}
                title={connection => {
                    const name = isolate(connection.label)

                    return t`Disconnect ${name}?`
                }}
                description={() =>
                    t`Check that you can sign in another way first.`
                }
                confirmText={t`Disconnect`}
                onConfirm={unlink}
            />
        </Card>
    )
}

export default OAuthConnectionsCard
