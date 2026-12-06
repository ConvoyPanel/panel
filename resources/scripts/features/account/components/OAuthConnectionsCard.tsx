import {
    type OAuthConnection,
    oauthConnectionQueries,
    unlinkOAuthConnection,
    useOAuthConnections,
} from '@/features/account/oauth/api.ts'
import { oauthProviders, oauthRedirectUrl } from '@/features/auth/oauth.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import {
    type Icon,
    IconBrandGithub,
    IconBrandGitlab,
    IconBrandGoogle,
    IconPlugConnected,
} from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

const ICONS: Record<string, Icon> = {
    google: IconBrandGoogle,
    github: IconBrandGithub,
    gitlab: IconBrandGitlab,
}

const OAuthConnectionsCard = () => {
    const providers = oauthProviders()
    const confirm = useConfirmationStore(state => state.confirm)
    const mutate = useQueryMutator<OAuthConnection[]>(
        oauthConnectionQueries.all()
    )

    const {
        data: connections,
        isLoading,
        isError,
        refetch,
    } = useOAuthConnections()

    const { mutate: unlink } = useMutation({
        mutationFn: (connection: OAuthConnection) =>
            unlinkOAuthConnection(connection.id),
        onSuccess: (_, connection) => {
            mutate(list => list?.filter(c => c.id !== connection.id))
            toast.add({
                title: `Disconnected ${connection.label}`,
                type: 'success',
            })
        },
        onError: () =>
            toast.add({
                title: "Couldn't disconnect the account",
                type: 'error',
            }),
    })

    // No providers configured on this install: don't render an empty card.
    if (providers.length === 0) {
        return null
    }

    const connectionFor = (providerId: string): OAuthConnection | undefined =>
        connections?.find(c => c.provider === providerId)

    const handleDisconnect = async (connection: OAuthConnection) => {
        const confirmed = await confirm({
            title: `Disconnect ${connection.label}?`,
            description: `You won't be able to sign in with ${connection.label} anymore. Check that you can sign in another way first.`,
            confirmText: 'Disconnect',
            confirmButton: { variant: 'destructive' },
            cancelButton: { variant: 'ghost' },
        })
        if (!confirmed) return

        unlink(connection)
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle>Connected accounts</CardTitle>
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
                                            handleDisconnect(connection)
                                        }
                                    >
                                        Disconnect
                                    </Button>
                                ) : (
                                    <Button
                                        variant={'outline'}
                                        size={'sm'}
                                        onClick={() => {
                                            window.location.href =
                                                oauthRedirectUrl(provider.id)
                                        }}
                                    >
                                        Connect
                                    </Button>
                                )}
                            </CardRow>
                        )
                    })}
                </CardContent>
            )}
        </Card>
    )
}

export default OAuthConnectionsCard
