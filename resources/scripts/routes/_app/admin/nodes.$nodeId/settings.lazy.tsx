import Can from '@/features/auth/components/Can.tsx'
import OveragePenaltyFields from '@/features/bandwidth/components/OveragePenaltyFields.tsx'
import { overagePenaltyDefaults } from '@/features/bandwidth/overage-penalty.ts'
import {
    nodeQueries,
    nodeUpdateSchema,
    updateNode,
    useNode,
} from '@/features/nodes/api.ts'
import NodeStatusIndicator from '@/features/nodes/components/NodeStatusIndicator.tsx'
import AnchorSection from '@/features/nodes/components/sections/AnchorSection.tsx'
import ConnectionSection from '@/features/nodes/components/sections/ConnectionSection.tsx'
import DeleteSection from '@/features/nodes/components/sections/DeleteSection.tsx'
import GeneralSection from '@/features/nodes/components/sections/GeneralSection.tsx'
import SpecificationsSection from '@/features/nodes/components/sections/SpecificationsSection.tsx'
import VmidSection from '@/features/nodes/components/sections/VmidSection.tsx'
import useNodeDeletion from '@/features/nodes/hooks/use-node-deletion.tsx'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Node } from '@/types/node.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { formatNameservers } from '@/utils/nameservers.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute, useNavigate } from '@tanstack/react-router'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Badge } from '@/components/ui/Badge.tsx'
import { Button } from '@/components/ui/Button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import FormToolbar from '@/components/ui/FormToolbar'
import { InputForm, SwitchRow } from '@/components/ui/Forms'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

const mebibytes = 1024 * 1024

const defaultsFromNode = (node: Node): z.input<typeof nodeUpdateSchema> =>
    ({
        displayName: node.displayName,
        tags: node.tags,
        fqdn: node.fqdn,
        name: node.name,
        shouldVerifyTls: node.shouldVerifyTls,
        socketCount: String(node.socketCount),
        coreCount: String(node.coreCount),
        cpuCount: String(node.cpuCount),
        // Floored, like the connection test: an enrolled node stores Anchor's
        // byte count, which is rarely a whole MiB.
        memory: String(Math.floor(node.memory / mebibytes)),
        memoryOverallocate: String(node.memoryOverallocate),
        cpuOverallocate:
            node.cpuOverallocate === null ? '' : String(node.cpuOverallocate),
        isAcceptingServers: node.isAcceptingServers,
        nameservers: formatNameservers(node.nameservers),
        ...overagePenaltyDefaults(node.overagePenalty),
    }) as unknown as z.input<typeof nodeUpdateSchema>

/**
 * The line under the heading: whether Convoy can reach the node and puts new
 * servers on it, and the address it reaches it at.
 */
const IdentityLine = ({ node }: { node: Node }) => (
    <div
        className={
            'text-muted-foreground -mt-0.5 flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1'
        }
    >
        {/* Reads `node.status`, already on the record this page loads, so the
            connection test below reads as confirmation rather than the only
            signal on the page. */}
        <NodeStatusIndicator node={node} />
        {!node.isAcceptingServers && (
            <Badge variant={'warning'}>
                <Trans>Not taking servers</Trans>
            </Badge>
        )}
        <span
            aria-hidden
            className={'bg-placeholder size-[3px] rounded-full'}
        />
        <span className={'min-w-0 truncate'}>{node.fqdn}</span>
    </div>
)

const NodeSettings = () => {
    const { t } = useLingui()
    const { nodeId } = Route.useParams()
    const numericNodeId = Number(nodeId)
    const { data: node, isLoading } = useNode(numericNodeId)
    const mutateNode = useQueryMutator<Node>(
        nodeQueries.detail(numericNodeId).queryKey
    )
    const mutateNodeLists = useQueryMutator(nodeQueries.lists())
    const navigate = useNavigate()
    const { confirmAndDelete, dialog: deleteDialog } = useNodeDeletion({
        // This page is about to 404, so leave for the list.
        onDeleted: () => void navigate({ to: '/admin/nodes' }),
    })

    const form = useForm<z.input<typeof nodeUpdateSchema>>({
        resolver: zodResolver(nodeUpdateSchema),
    })

    const { isDirty } = form.formState

    // The node is read again while the page is open. What someone is typing stays.
    useEffect(() => {
        if (node && !isDirty) form.reset(defaultsFromNode(node))
    }, [form, node, isDirty])

    const { mutateAsync: save } = useMutation({
        mutationFn: (payload: z.infer<typeof nodeUpdateSchema>) =>
            updateNode(numericNodeId, payload),
        onSuccess: async updatedNode => {
            await mutateNode(() => updatedNode)
            form.reset(defaultsFromNode(updatedNode))
            await mutateNodeLists()
            toast.add({ title: t`Node saved`, type: 'success' })
        },
    })

    const submit = async ({
        memory,
        ...data
    }: z.infer<typeof nodeUpdateSchema>) => {
        try {
            await save({
                ...data,
                memory: memory * mebibytes,
            })
        } catch (e) {
            const handled = handleFormErrors(e, form.setError, {
                'overage_penalty': 'overagePenaltyMode',
                'overage_penalty.action': 'overagePenaltyAction',
                'overage_penalty.rate': 'overagePenaltyRate',
            })
            if (!handled) {
                toast.add({ title: t`Couldn’t save the node.`, type: 'error' })
            }
        }
    }

    if (isLoading || !node) {
        return (
            <div className={'mx-auto flex w-full max-w-4xl flex-col gap-4'}>
                <Skeleton className={'h-12'} />
                <Skeleton className={'rounded-tray h-96'} />
            </div>
        )
    }

    return (
        <>
            <Form {...form} permission='nodes.manage'>
                <form noValidate onSubmit={form.handleSubmit(submit as any)}>
                    {/* Capped so the fields keep a readable measure: AppLayout gives
                    the page up to 1600px, and a form stretched that far pulls
                    each label away from its own control. */}
                    <div className={'mx-auto w-full max-w-4xl'}>
                        <FormToolbar
                            title={t`Settings`}
                            actions={
                                <>
                                    {/* Only offered once there is something to
                                    discard, so the bar stays quiet at rest. */}
                                    {isDirty && (
                                        <Button
                                            type={'button'}
                                            variant={'ghost'}
                                            onClick={() =>
                                                form.reset(
                                                    defaultsFromNode(node)
                                                )
                                            }
                                        >
                                            <Trans>Discard</Trans>
                                        </Button>
                                    )}
                                    <FormButton disabled={!isDirty}>
                                        <Trans>Save changes</Trans>
                                    </FormButton>
                                </>
                            }
                        />
                        <IdentityLine node={node} />

                        <div className={'flex flex-col gap-4 pt-5'}>
                            <GeneralSection />
                            <Card>
                                <CardHeader>
                                    <CardTitle>
                                        <Trans>New servers</Trans>
                                    </CardTitle>
                                </CardHeader>
                                <CardContent variant={'flush'}>
                                    <SwitchRow
                                        name={'isAcceptingServers'}
                                        label={t`Take new servers`}
                                        description={t`Off, no server is created on this node or migrated to it. Its servers keep running, and guests already on it can still be imported.`}
                                    />
                                </CardContent>
                                <CardContent className={'border-t'}>
                                    <InputForm
                                        name={'nameservers'}
                                        technical
                                        label={t`Nameservers`}
                                        placeholder={'1.1.1.1 1.0.0.1'}
                                        className={'font-mono'}
                                        description={t`For servers built on this node whose pool sets none. Up to 3, separated by spaces. Blank uses the ones in Settings.`}
                                    />
                                </CardContent>
                            </Card>
                            <ConnectionSection
                                nodeId={numericNodeId}
                                agentUrlOverride={node.agentPublicUrl}
                            />
                            <AnchorSection node={node} />
                            <SpecificationsSection />
                            <VmidSection nodeId={numericNodeId} />

                            <Card>
                                <CardHeader>
                                    <CardTitle>
                                        <Trans>Bandwidth</Trans>
                                    </CardTitle>
                                </CardHeader>
                                <CardContent>
                                    <OveragePenaltyFields
                                        inheritedFrom={
                                            node.defaultOveragePenalty
                                        }
                                        inheritedLabel={'global'}
                                    />
                                </CardContent>
                            </Card>

                            <Can permission='nodes.manage'>
                                <DeleteSection
                                    onDelete={() => void confirmAndDelete(node)}
                                />
                            </Can>
                        </div>
                    </div>
                </form>
            </Form>
            {/* Outside the form: it has one of its own, whose submit would save this one. */}
            {deleteDialog}
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/nodes/$nodeId/settings')({
    component: NodeSettings,
})
