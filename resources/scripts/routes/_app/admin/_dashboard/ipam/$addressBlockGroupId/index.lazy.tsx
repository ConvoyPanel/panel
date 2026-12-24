import Can from '@/features/auth/components/Can.tsx'
import { useAddressBlockGroup } from '@/features/ipam/api.ts'
import AddressBlockTab from '@/features/ipam/components/AddressBlock/AddressBlockTab.tsx'
import AttachedNodesTab from '@/features/ipam/components/AddressBlock/AttachedNodesTab.tsx'
import AddressPoolCard from '@/features/ipam/components/AddressPoolCard.tsx'
import EditBlockGroupModal from '@/features/ipam/components/EditBlockGroupModal.tsx'
import IdentityLine from '@/features/ipam/components/IdentityLine.tsx'
import NatPoolOwner from '@/features/ipam/components/NatPoolOwner.tsx'
import useBlockGroupModalStore from '@/features/ipam/hooks/use-block-group-modal-store.ts'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import { Trans } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'
import { parseAsStringLiteral, useQueryState } from 'nuqs'

import { Button } from '@/components/ui/Button'
import { PageToolbar } from '@/components/ui/PageToolbar'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/Tabs'
import { Heading } from '@/components/ui/Typography'

const TabCount = ({ value }: { value: number | undefined }) =>
    value === undefined ? null : (
        <span className={'text-muted-foreground tabular-nums'}>{value}</span>
    )

const GroupBlocks = () => {
    const { data: group, refetch } = useAddressBlockGroup()
    const openModal = useOpenModal(useBlockGroupModalStore)
    const [tab, setTab] = useQueryState(
        'tab',
        parseAsStringLiteral(['blocks', 'nodes']).withDefault('blocks')
    )

    return (
        <>
            <div className={'flex min-w-0 flex-col gap-1.5'}>
                <Heading className={'break-words'}>
                    <bdi>{group?.name}</bdi>
                </Heading>
                {/* The group's own description, written by whoever made it:
                    the identity line under the heading, not a subtitle. */}
                <IdentityLine
                    parts={[
                        group?.natNetwork && (
                            <NatPoolOwner network={group.natNetwork} />
                        ),
                        group?.description,
                    ]}
                />
            </div>
            <PageToolbar
                actions={
                    group && (
                        <Can permission={'address-block-groups.manage'}>
                            <Button
                                variant={'outline'}
                                onClick={() => openModal('edit', group)}
                            >
                                <Trans>Edit</Trans>
                            </Button>
                        </Can>
                    )
                }
            />
            <AddressPoolCard group={group} />
            <Tabs value={tab} onValueChange={value => setTab(value)}>
                <TabsList>
                    <TabsTrigger value={'blocks'}>
                        <Trans>Blocks</Trans>
                        <TabCount value={group?.addressBlocksCount} />
                    </TabsTrigger>
                    <TabsTrigger value={'nodes'}>
                        <Trans>Nodes</Trans>
                        <TabCount value={group?.nodesCount} />
                    </TabsTrigger>
                </TabsList>
                <AddressBlockTab />
                <AttachedNodesTab />
            </Tabs>
            {/* Delete stays on the list of pools: removing the pool
                from the page that is about it would leave the reader on a
                route that no longer resolves. */}
            <EditBlockGroupModal mutate={async () => void (await refetch())} />
        </>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/ipam/$addressBlockGroupId/'
)({
    component: GroupBlocks,
})
