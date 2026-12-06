import ServerCard from '@/features/overview/components/client/ServerCard.tsx'
import { serverQueries } from '@/features/servers/api.ts'
import usePagination from '@/hooks/use-pagination.ts'
import { IconServerOff } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Card, CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import { ItemGroup } from '@/components/ui/Item'
import LengthAwarePaginator from '@/components/ui/Pagination/LengthAwarePaginator.tsx'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { Heading } from '@/components/ui/Typography'

export const Route = createLazyFileRoute('/_app/_dashboard/')({
    component: Dashboard,
})

function Dashboard() {
    const { page, setPage } = usePagination()
    const { data, isLoading, isError, refetch } = useQuery(
        serverQueries.list({ page })
    )

    return (
        <>
            <Heading>My Servers</Heading>
            {isError && !data ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : isLoading ? (
                <ItemGroup className={'gap-3'}>
                    {/* Sized to the real row (py-3 around a title + hostname),
                        so the list doesn't jump when the data lands. */}
                    {Array.from({ length: 4 }).map((_, index) => (
                        <Skeleton
                            key={index}
                            className={'h-[4.25rem] w-full'}
                        />
                    ))}
                </ItemGroup>
            ) : !data || data.items.length === 0 ? (
                <Card>
                    <CardContent>
                        <SimpleEmptyState
                            icon={IconServerOff}
                            title={'No servers'}
                            description={
                                'Servers assigned to your account will appear here.'
                            }
                        />
                    </CardContent>
                </Card>
            ) : (
                <LengthAwarePaginator
                    page={page}
                    data={data}
                    onPageChange={setPage}
                >
                    {({ items }) => (
                        <ItemGroup className={'gap-3'}>
                            {items.map(server => (
                                <ServerCard key={server.id} server={server} />
                            ))}
                        </ItemGroup>
                    )}
                </LengthAwarePaginator>
            )}
        </>
    )
}
