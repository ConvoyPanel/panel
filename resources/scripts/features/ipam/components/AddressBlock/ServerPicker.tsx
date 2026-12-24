import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import {
    type CompatibleServer,
    getCompatibleServers,
    useAttachedNodes,
} from '@/features/ipam/api.ts'
import { useServer } from '@/features/servers/admin/api.ts'
import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import { IconCheck, IconServer } from '@tabler/icons-react'
import { useController } from 'react-hook-form'

import { ResourceComboboxForm } from '@/components/ui/Forms'
import Skeleton from '@/components/ui/Skeleton.tsx'

interface Props {
    addressBlockGroupId: number
}

const ServerPicker = ({ addressBlockGroupId }: Props) => {
    const { t } = useLingui()
    const { field } = useController<{
        serverId: string
    }>({
        name: 'serverId',
    })
    const canSeeServers = useAdminPermission('servers.read')
    const { data: selectedServer, isLoading: isLoadingSelection } = useServer(
        canSeeServers && field.value ? Number(field.value) : null
    )

    const { data: nodes } = useAttachedNodes(addressBlockGroupId, {})

    return (
        <ResourceComboboxForm<CompatibleServer>
            queryKey={`compatible-servers-${addressBlockGroupId}`}
            accessorKey={'id'}
            name={'serverId'}
            fetcher={(query, page) =>
                getCompatibleServers(
                    addressBlockGroupId,
                    {
                        page: page,
                        filters: {
                            '*': query,
                        },
                    },
                    ['node']
                )
            }
            renderItem={(server, isSelected) => (
                <>
                    <dl className={'flex grow flex-col overflow-hidden'}>
                        <dt className={'truncate'}>{server.name}</dt>
                        {server.node && (
                            <dd
                                className={
                                    'text-hint text-muted-foreground truncate'
                                }
                            >
                                {server.node.displayName}
                            </dd>
                        )}
                    </dl>

                    <IconCheck
                        className={cn(
                            'shrink-0',
                            isSelected ? 'opacity-100' : 'opacity-0'
                        )}
                    />
                </>
            )}
            renderTrigger={listed => (
                <>
                    {isLoadingSelection ? (
                        <Skeleton className={'h-3 w-24'} />
                    ) : (
                        (selectedServer?.name ??
                        listed?.name ??
                        t`Select a server`)
                    )}

                    <IconServer className={'ml-auto size-4 opacity-50'} />
                </>
            )}
            label={t`Server`}
            searchPlaceholder={t`Search servers`}
            // Only servers on nodes that use the pool are listed.
            nothingFoundMessage={
                nodes?.pagination.total === 0
                    ? t`No node uses this pool. Attach one on the pool's Nodes page first.`
                    : t`No servers found on the nodes that use this pool`
            }
        />
    )
}

export default ServerPicker
