import { useRelays } from '@/features/anchors/api.ts'
import {
    type ConnectivityPath,
    type ConnectivityRow,
    type ConnectivityState,
    type NodeConnectivity,
    agentUrlSchema,
    panelUrlSchema,
    relaySchema,
    useNodeConnectivity,
    useUpdateNodeConnectivity,
} from '@/features/nodes/connectivity.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Link } from '@tanstack/react-router'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { Badge } from '@/components/ui/Badge.tsx'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm, SelectForm } from '@/components/ui/Forms'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import Skeleton from '@/components/ui/Skeleton.tsx'
import StatusDot, {
    type StatusTone,
} from '@/components/ui/Status/StatusDot.tsx'
import { toast } from '@/components/ui/Toast'

const labels: Record<ConnectivityPath, string> = {
    proxmox: 'Proxmox API',
    agent_to_panel: 'Agent to panel',
    panel_to_agent: 'Panel to agent',
    console: 'Console',
}

const states: Record<ConnectivityState, { tone: StatusTone; label: string }> = {
    ok: { tone: 'success', label: 'Working' },
    warning: { tone: 'warning', label: 'Needs attention' },
    failed: { tone: 'danger', label: 'Failing' },
    unknown: { tone: 'unknown', label: 'Unknown' },
    off: { tone: 'neutral', label: 'Off' },
}

type Editor = 'agent_url' | 'panel_url' | 'relay'

const editorFor: Partial<Record<ConnectivityPath, Editor>> = {
    agent_to_panel: 'panel_url',
    panel_to_agent: 'agent_url',
    console: 'relay',
}

const PathRow = ({
    nodeId,
    row,
    onEdit,
}: {
    nodeId: number
    row: ConnectivityRow
    onEdit: (editor: Editor) => void
}) => {
    const state = states[row.state]
    const editor = editorFor[row.path]

    return (
        <CardRow className={'flex-col items-stretch gap-1 py-2.5'}>
            <div className={'flex items-center justify-between gap-3'}>
                <span className={'text-muted-foreground'}>
                    {labels[row.path]}
                </span>
                <StatusDot tone={state.tone} strong={row.state !== 'ok'}>
                    {state.label}
                </StatusDot>
            </div>
            <div className={'flex min-w-0 items-center gap-2'}>
                <span
                    className={
                        'text-foreground min-w-0 flex-1 font-mono text-[13px] break-all'
                    }
                >
                    {row.address ?? 'No address'}
                </span>
                {row.overridden && <Badge variant={'subtle'}>Set here</Badge>}
                {editor ? (
                    <Button
                        variant={'ghost'}
                        size={'sm'}
                        type={'button'}
                        onClick={() => onEdit(editor)}
                    >
                        Change
                    </Button>
                ) : (
                    <Button variant={'ghost'} size={'sm'} asChild>
                        <Link
                            to={'/admin/nodes/$nodeId/settings'}
                            params={{ nodeId: String(nodeId) }}
                        >
                            Change
                        </Link>
                    </Button>
                )}
            </div>
            {row.detail && (
                <p
                    className={
                        row.state === 'failed'
                            ? 'text-hint text-danger-text'
                            : 'text-hint text-muted-foreground'
                    }
                >
                    {row.detail}
                </p>
            )}
        </CardRow>
    )
}

const saved = () => toast.add({ title: 'Connectivity saved', type: 'success' })
const failed = () =>
    toast.add({ title: 'Couldn’t save the change.', type: 'error' })

const AddressDialog = ({
    nodeId,
    editor,
    connectivity,
    onClose,
}: {
    nodeId: number
    editor: 'agent_url' | 'panel_url'
    connectivity: NodeConnectivity
    onClose: () => void
}) => {
    const update = useUpdateNodeConnectivity(nodeId)
    const isAgent = editor === 'agent_url'
    const name = isAgent ? 'agentPublicUrl' : 'agentPanelUrlOverride'
    const current =
        (isAgent
            ? connectivity.agentUrlOverride
            : connectivity.panelUrlOverride) ?? ''

    const form = useForm<Record<typeof name, string>>({
        resolver: zodResolver(
            isAgent ? agentUrlSchema : panelUrlSchema
        ) as never,
        defaultValues: { [name]: current } as Record<typeof name, string>,
    })

    const submit = async (values: Record<typeof name, string>) => {
        try {
            await update.mutateAsync({ [name]: values[name] })
            saved()
            onClose()
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) failed()
        }
    }

    return (
        <ResponsiveDialogContent>
            <ResponsiveDialogHeader>
                <ResponsiveDialogTitle>
                    {isAgent ? 'Agent address' : 'Panel address for this node'}
                </ResponsiveDialogTitle>
                <ResponsiveDialogDescription>
                    {isAgent
                        ? 'Where the panel and relays reach this node’s agent. Leave blank to use the node’s FQDN on port 2115.'
                        : 'Where this node’s agent reaches the panel. Leave blank to use the panel URL from Anchor settings.'}
                </ResponsiveDialogDescription>
            </ResponsiveDialogHeader>
            <Form {...form}>
                <form onSubmit={form.handleSubmit(submit)}>
                    <ResponsiveDialogBody>
                        <InputForm
                            name={name}
                            label={'URL'}
                            placeholder={
                                isAgent
                                    ? 'https://pve.example.com:2115'
                                    : 'https://panel.example.com'
                            }
                        />
                    </ResponsiveDialogBody>
                    <ResponsiveDialogFooter className={'mt-4'}>
                        <ResponsiveDialogClose
                            render={
                                <Button variant={'ghost'} type={'button'}>
                                    Cancel
                                </Button>
                            }
                        />
                        <FormButton>Save</FormButton>
                    </ResponsiveDialogFooter>
                </form>
            </Form>
        </ResponsiveDialogContent>
    )
}

const RelayDialog = ({
    nodeId,
    connectivity,
    defaultRelayName,
    onClose,
}: {
    nodeId: number
    connectivity: NodeConnectivity
    defaultRelayName: string | null
    onClose: () => void
}) => {
    const update = useUpdateNodeConnectivity(nodeId)
    const { data: relays } = useRelays({ perPage: 100 })

    const form = useForm({
        resolver: zodResolver(relaySchema),
        defaultValues: {
            relayId:
                connectivity.relayIsDefault || connectivity.relayId === null
                    ? 'default'
                    : String(connectivity.relayId),
        },
    })

    const submit = async (values: { relayId: string }) => {
        try {
            await update.mutateAsync({ relayId: values.relayId })
            saved()
            onClose()
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) failed()
        }
    }

    return (
        <ResponsiveDialogContent>
            <ResponsiveDialogHeader>
                <ResponsiveDialogTitle>Console relay</ResponsiveDialogTitle>
                <ResponsiveDialogDescription>
                    Browsers open this node’s consoles through the relay.
                </ResponsiveDialogDescription>
            </ResponsiveDialogHeader>
            <Form {...form}>
                <form onSubmit={form.handleSubmit(submit)}>
                    <ResponsiveDialogBody>
                        <SelectForm
                            name={'relayId'}
                            label={'Relay'}
                            items={[
                                {
                                    value: 'default',
                                    label: defaultRelayName
                                        ? `Panel default (${defaultRelayName})`
                                        : 'Panel default (none set)',
                                },
                                ...(relays?.items ?? []).map(relay => ({
                                    value: String(relay.id),
                                    label: relay.name,
                                })),
                            ]}
                        />
                    </ResponsiveDialogBody>
                    <ResponsiveDialogFooter className={'mt-4'}>
                        <ResponsiveDialogClose
                            render={
                                <Button variant={'ghost'} type={'button'}>
                                    Cancel
                                </Button>
                            }
                        />
                        <FormButton>Save</FormButton>
                    </ResponsiveDialogFooter>
                </form>
            </Form>
        </ResponsiveDialogContent>
    )
}

/**
 * Each way traffic moves between the panel, this node and a browser, with
 * whether it works and the one place to change it. Addresses the panel works
 * out for itself are shown as such; the ones set on this node say so.
 */
const ConnectivityCard = ({ nodeId }: { nodeId: number }) => {
    const { data: connectivity } = useNodeConnectivity(nodeId)
    const { data: relays } = useRelays({ perPage: 100 })
    const [editor, setEditor] = useState<Editor | null>(null)

    const defaultRelayName =
        relays?.items.find(relay => relay.isDefault)?.name ?? null

    return (
        <Card>
            <CardHeader>
                <CardTitle>Connectivity</CardTitle>
            </CardHeader>
            {connectivity ? (
                <CardContent variant={'rows'}>
                    {connectivity.rows
                        // Without an agent the other three paths do not exist.
                        .filter(
                            row =>
                                connectivity.hasAgent || row.path === 'proxmox'
                        )
                        .map(row => (
                            <PathRow
                                key={row.path}
                                nodeId={nodeId}
                                row={row}
                                onEdit={setEditor}
                            />
                        ))}
                    {!connectivity.hasAgent && (
                        <CardRow>
                            <span className={'text-muted-foreground'}>
                                Anchor agent
                            </span>
                            <StatusDot tone={'neutral'}>
                                Not installed
                            </StatusDot>
                        </CardRow>
                    )}
                </CardContent>
            ) : (
                <CardContent>
                    <Skeleton className={'h-40 w-full'} />
                </CardContent>
            )}

            <ResponsiveDialog
                open={editor !== null}
                onOpenChange={open => !open && setEditor(null)}
            >
                {connectivity && editor === 'relay' && (
                    <RelayDialog
                        nodeId={nodeId}
                        connectivity={connectivity}
                        defaultRelayName={defaultRelayName}
                        onClose={() => setEditor(null)}
                    />
                )}
                {connectivity &&
                    (editor === 'agent_url' || editor === 'panel_url') && (
                        <AddressDialog
                            key={editor}
                            nodeId={nodeId}
                            editor={editor}
                            connectivity={connectivity}
                            onClose={() => setEditor(null)}
                        />
                    )}
            </ResponsiveDialog>
        </Card>
    )
}

export default ConnectivityCard
