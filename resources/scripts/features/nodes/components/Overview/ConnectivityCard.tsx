import { useRelays } from '@/features/anchors/api.ts'
import CommandBlock from '@/features/anchors/components/CommandBlock.tsx'
import Can from '@/features/auth/components/Can.tsx'
import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import {
    type ConnectivityPath,
    type ConnectivityRow,
    type ConnectivityState,
    type NodeConnectivity,
    agentUrlSchema,
    panelUrlSchema,
    relaySchema,
    useNodeConnectivity,
    useRetryNodeConnectivity,
    useUpdateNodeConnectivity,
} from '@/features/nodes/connectivity.ts'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { setFormError } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import type { MessageDescriptor } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'
import { Fragment, useState } from 'react'
import { useForm } from 'react-hook-form'

import { Badge } from '@/components/ui/Badge.tsx'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardHeader,
    CardRow,
    CardTitle,
    cardContentVariants,
} from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm, SelectForm } from '@/components/ui/Forms'
import {
    IsoArt,
    type IsoScene,
    standingScenes,
} from '@/components/ui/Illustrations'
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
import StatusDot from '@/components/ui/Status/StatusDot.tsx'
import { toast } from '@/components/ui/Toast'

const labels: Record<ConnectivityPath, MessageDescriptor> = {
    agent_to_panel: msg`Agent to panel`,
    panel_to_agent: msg`Panel to agent`,
    console: msg`Console`,
}

/** Top to bottom in the diagram, and the order of the list under it. */
const order: ConnectivityPath[] = [
    'panel_to_agent',
    'agent_to_panel',
    'console',
]

const states: Record<ConnectivityState, MessageDescriptor> = {
    ok: msg`Working`,
    warning: msg`Needs attention`,
    failed: msg`Failing`,
    unknown: msg`Unknown`,
    off: msg`Off`,
}

type Editor = 'agent_url' | 'panel_url' | 'relay'

const editorFor: Record<ConnectivityPath, Editor> = {
    agent_to_panel: 'panel_url',
    panel_to_agent: 'agent_url',
    console: 'relay',
}

/** The dashes of a failing path, as the ghosts in the illustrations are drawn. */
const DASH = '3 3.5'

type Tone = 'neutral' | 'warning' | 'danger'

/** A path that works but goes unverified is a caution, like a warning. */
const toneOf = (row: ConnectivityRow): Tone =>
    row.state === 'failed'
        ? 'danger'
        : row.state === 'warning' || row.unverified
          ? 'warning'
          : 'neutral'

const toneText: Record<Tone, string> = {
    neutral: 'text-muted-foreground',
    warning: 'text-warning-text',
    danger: 'text-danger-text',
}

/**
 * What sits on a path's line: a closed lock whose keyhole is the state's
 * color, an open one where the certificate goes unchecked, a cross where the
 * path is failing.
 */
const markFor = (row: ConnectivityRow): IsoScene => {
    if (row.state === 'failed') return standingScenes.fail
    if (row.unverified) return standingScenes.lockOpen
    if (row.state === 'warning') return standingScenes.lockWarning
    if (row.state === 'unknown') return standingScenes.lockUnknown
    return standingScenes.lock
}

/** An open arrowhead in the current text color, pointing right. */
const Chevron = ({ className }: { className?: string }) => (
    <svg
        viewBox={'0 0 6 9'}
        className={cn('h-[9px] w-1.5 overflow-visible', className)}
        fill={'none'}
        stroke={'currentColor'}
        strokeWidth={1.5}
        strokeLinecap={'round'}
        strokeLinejoin={'round'}
    >
        <path d={'M1 0.5 5 4.5 1 8.5'} />
    </svg>
)

/**
 * One straight piece of an arrow, in the current text color: a thin line,
 * with an open chevron at the end it points to.
 */
const Segment = ({
    head,
    dashed,
    className,
}: {
    head?: 'start' | 'end'
    dashed?: boolean
    className?: string
}) => (
    <span className={cn('relative block h-2', className)}>
        <svg
            className={'absolute inset-0 size-full overflow-visible'}
            fill={'none'}
            stroke={'currentColor'}
            strokeWidth={1.5}
            strokeLinecap={'round'}
        >
            <line
                x1={0.75}
                y1={4}
                x2={'100%'}
                y2={4}
                strokeDasharray={dashed ? DASH : undefined}
            />
        </svg>
        {head && (
            <Chevron
                className={cn(
                    'absolute top-1/2 -translate-y-1/2',
                    head === 'end' ? '-right-px' : '-left-px -scale-x-100'
                )}
            />
        )}
    </span>
)

/** A path's mark, in a gap in its line, with the path's name beside it. */
const Mark = ({
    row,
    labelClassName,
}: {
    row: ConnectivityRow
    labelClassName?: string
}) => {
    const { i18n } = useLingui()

    return (
        <span className={'bg-card relative flex items-center px-1 @xl:px-2'}>
            <span
                className={cn(
                    'absolute right-full bottom-1/2 mb-1.5 text-xs whitespace-nowrap',
                    toneText[toneOf(row)],
                    labelClassName
                )}
            >
                {i18n._(labels[row.path])}
            </span>
            <IsoArt scene={markFor(row)} scale={0.9} />
        </span>
    )
}

/**
 * One path between the panel and the node: an arrow with the path's mark in
 * a gap near its head and its name over its tail.
 */
const PathLine = ({
    row,
    to,
    labelClassName,
}: {
    row: ConnectivityRow
    to: 'left' | 'right'
    labelClassName?: string
}) => {
    const { i18n } = useLingui()
    const failed = row.state === 'failed'

    const parts = [
        <span key={'tail'} className={'relative min-w-2 flex-1'}>
            <Segment dashed={failed} />
            <span
                className={cn(
                    'absolute bottom-full mb-1 text-xs whitespace-nowrap',
                    to === 'right' ? 'left-0' : 'right-0',
                    toneText[toneOf(row)],
                    labelClassName
                )}
            >
                {i18n._(labels[row.path])}
            </span>
        </span>,
        <IsoArt key={'mark'} scene={markFor(row)} scale={0.9} />,
        <Segment
            key={'head'}
            head={to === 'right' ? 'end' : 'start'}
            dashed={failed}
            className={'w-4 shrink-0 @xl:w-7'}
        />,
    ]

    return (
        <div
            className={cn(
                'flex h-[30px] items-center gap-1 @xl:gap-2',
                failed ? 'text-danger-text' : 'text-foreground'
            )}
        >
            {to === 'right' ? parts : parts.reverse()}
        </div>
    )
}

/** Art drawn at the diagram's scale (`--art`), which follows the card's width. */
const Art = ({ scene, className }: { scene: IsoScene; className?: string }) => (
    <IsoArt
        scene={scene}
        className={className}
        style={{
            width: `calc(var(--art) * ${Math.round(scene.width)}px)`,
            height: 'auto',
        }}
    />
)

const Caption = ({
    label,
    sub,
    subClassName,
    className,
}: {
    label: string
    /** A second line: which relay. */
    sub?: string | null
    subClassName?: string
    className?: string
}) => (
    <div
        className={cn(
            'flex flex-col items-center text-xs @xl:text-sm',
            className
        )}
    >
        <span className={'text-foreground font-medium'}>{label}</span>
        {sub && (
            <span
                className={cn(
                    'max-w-40 truncate text-xs',
                    subClassName ?? 'text-muted-foreground'
                )}
            >
                {sub}
            </span>
        )}
    </div>
)

/** The height of the two lines between panel and node. */
const LANES = 78

/**
 * The console's path, which does not go through the panel: up from the
 * browser, over the panel and down into the node, by way of the relay when
 * there is one. The box's top edge is the line; its sides come down to the
 * browser and the node, so it is inset by half of each one's width.
 */
const ConsoleRoute = ({
    row,
    relayName,
    labelClassName,
}: {
    row: ConnectivityRow
    /** Null when browsers reach the agent directly. */
    relayName: string | null
    labelClassName?: string
}) => {
    const { browser, panel, node, relay, relayGhost } = standingScenes
    const failed = row.state === 'failed'
    const relayed = relayName !== null
    const half = (px: number) => `calc(var(--art) * ${Math.round(px / 2)}px)`
    const tallest = Math.round(
        Math.max(browser.height, panel.height, node.height)
    )

    return (
        <div
            className={cn(
                'relative col-span-full row-start-1',
                failed ? 'text-danger-text' : 'text-foreground'
            )}
            style={{
                marginLeft: half(browser.width),
                marginRight: half(node.width),
                // Down through the row gap and the space over the browser,
                // which is centered in a row as tall as its tallest art or the
                // lines, to 4px short of it.
                marginBottom: `calc((var(--art) * ${Math.round(browser.height)}px - max(var(--art) * ${tallest}px, ${LANES}px)) / 2 - 8px)`,
                // Clear of the first line's name, and of the relay when it
                // sits on the line.
                height: relayed
                    ? `calc(${half(relay.height)} + 1.75rem)`
                    : '3.25rem',
            }}
        >
            {/* A rounded box twice the height, so only its top corners show. */}
            <svg
                className={'absolute inset-0 size-full'}
                fill={'none'}
                stroke={'currentColor'}
                strokeWidth={1.5}
            >
                <rect
                    x={0.75}
                    y={0.75}
                    rx={10}
                    style={{ width: 'calc(100% - 1.5px)', height: '200%' }}
                    strokeDasharray={failed ? DASH : undefined}
                />
            </svg>
            <svg
                viewBox={'0 0 9 6'}
                className={'absolute -right-[3.75px] bottom-0 h-1.5 w-[9px]'}
                fill={'none'}
                stroke={'currentColor'}
                strokeWidth={1.5}
                strokeLinecap={'round'}
                strokeLinejoin={'round'}
            >
                <path d={'M0.5 1 4.5 5 8.5 1'} />
            </svg>

            <div
                className={cn(
                    'absolute top-0 -translate-x-1/2 -translate-y-1/2',
                    relayed ? 'left-1/4' : 'left-1/2'
                )}
            >
                <Mark row={row} labelClassName={labelClassName} />
            </div>

            {relayed && (
                <div
                    className={
                        'bg-card absolute top-0 left-1/2 flex -translate-x-1/2 -translate-y-1/2 items-center gap-1 pr-1 @xl:gap-2 @xl:pr-2'
                    }
                >
                    <Chevron />
                    <Art scene={failed ? relayGhost : relay} />
                    <Caption
                        label={t`Relay`}
                        sub={relayName}
                        subClassName={failed ? toneText.danger : undefined}
                        className={
                            'absolute bottom-full left-1/2 mb-1 -translate-x-1/2'
                        }
                    />
                </div>
            )}
        </div>
    )
}

/** Actor columns counted from the right, where the node always is. */
const columns = ['col-end-[-1]', 'col-end-[-3]', 'col-end-[-5]']
const rows = ['row-start-1', 'row-start-2', 'row-start-3']

/**
 * Browser, panel and node in a row. The panel's two paths to the node are
 * the arrows between them; the console's goes over the panel. A path the node
 * does not have is not drawn, nor the browser when there is no console.
 *
 * The list under the diagram says everything it does, so it is hidden from
 * screen readers.
 */
const Diagram = ({ connectivity }: { connectivity: NodeConnectivity }) => {
    const find = (path: ConnectivityPath) =>
        connectivity.rows.find(row => row.path === path && row.state !== 'off')

    const consoleRow = find('console')
    const relayed = consoleRow !== undefined && connectivity.relayId !== null
    // Path names show once the arrows are long enough to carry them.
    const labelClassName = 'hidden @3xl:block'

    const actors = [
        ...(consoleRow
            ? [
                  {
                      id: 'browser',
                      scene: standingScenes.browser,
                      label: t`Browser`,
                  },
              ]
            : []),
        { id: 'panel', scene: standingScenes.panel, label: t`Panel` },
        { id: 'node', scene: standingScenes.node, label: t`Node` },
    ]
    // The console's route takes the first row when there is one.
    const top = consoleRow ? 2 : 1

    return (
        <div
            aria-hidden
            className={
                'grid items-center justify-center gap-x-1.5 gap-y-3 px-3 pt-7 pb-5 [--art:0.5] @xl:gap-x-4 @xl:px-4 @xl:pt-9 @xl:pb-6 @xl:[--art:0.7] @3xl:gap-x-5 @3xl:[--art:1]'
            }
            style={{
                gridTemplateColumns: consoleRow
                    ? 'auto minmax(0.5rem, 4rem) auto minmax(0, 11rem) auto'
                    : 'auto minmax(0, 11rem) auto',
                // Room over the line for the relay and its name.
                paddingTop: relayed
                    ? `calc(var(--art) * ${Math.round(standingScenes.relay.height / 2)}px + 4.25rem)`
                    : undefined,
            }}
        >
            {consoleRow && (
                <ConsoleRoute
                    row={consoleRow}
                    relayName={relayed ? (connectivity.relayName ?? '') : null}
                    labelClassName={labelClassName}
                />
            )}
            {actors.map((actor, index) => (
                <Fragment key={actor.id}>
                    <Art
                        scene={actor.scene}
                        className={cn(
                            'justify-self-center',
                            columns[actors.length - 1 - index],
                            rows[top - 1]
                        )}
                    />
                    {/* Zero wide, so the name cannot widen the column. */}
                    <Caption
                        label={actor.label}
                        className={cn(
                            'w-0 min-w-full self-start',
                            columns[actors.length - 1 - index],
                            rows[top]
                        )}
                    />
                </Fragment>
            ))}
            <div
                className={cn(
                    'col-end-[-2] flex flex-col gap-[18px]',
                    rows[top - 1]
                )}
            >
                {(['panel_to_agent', 'agent_to_panel'] as const).map(path => {
                    const row = find(path)

                    return (
                        row && (
                            <PathLine
                                key={path}
                                row={row}
                                to={
                                    path === 'agent_to_panel' ? 'left' : 'right'
                                }
                                labelClassName={labelClassName}
                            />
                        )
                    )
                })}
            </div>
        </div>
    )
}

const RetryButton = ({ nodeId }: { nodeId: number }) => {
    const retry = useRetryNodeConnectivity(nodeId)

    return (
        <Button
            variant={'outline'}
            size={'sm'}
            type={'button'}
            className={'mt-2'}
            loading={retry.isPending}
            onClick={() =>
                retry.mutate(undefined, {
                    onError: error =>
                        toast.add({ title: error.message, type: 'error' }),
                })
            }
        >
            <Trans>Try again</Trans>
        </Button>
    )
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
    const { i18n } = useLingui()
    const state = i18n._(states[row.state])
    const canManage = useAdminPermission('nodes.manage')

    // The diagram shows a working path as a closed lock; the list only speaks
    // up when there is something to say.
    const note = row.detail ?? (row.state === 'ok' ? null : state)

    return (
        <CardRow
            className={
                'grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-4 gap-y-0.5 py-2.5 @xl:grid-cols-[8rem_minmax(0,1fr)_auto]'
            }
        >
            <div className={'text-muted-foreground col-span-2 @xl:col-span-1'}>
                {i18n._(labels[row.path])}
                <span className={'sr-only'}>: {state}</span>
            </div>
            <div className={'min-w-0'}>
                <div className={'flex flex-wrap items-center gap-x-2 gap-y-1'}>
                    <span
                        className={
                            'text-foreground min-w-0 font-mono text-[13px] break-all'
                        }
                    >
                        {row.address ?? t`No address`}
                    </span>
                    {row.overridden && (
                        <Badge variant={'subtle'}>
                            <Trans>Custom</Trans>
                        </Badge>
                    )}
                </div>
                {note && (
                    <p
                        className={cn(
                            'text-hint mt-0.5',
                            toneText[toneOf(row)]
                        )}
                    >
                        {note}
                    </p>
                )}
                {row.command && (
                    <CommandBlock command={row.command} className={'mt-1.5'} />
                )}
                {row.reason && (
                    <p
                        className={
                            'text-hint text-muted-foreground mt-1 wrap-anywhere'
                        }
                    >
                        {row.reason}
                    </p>
                )}
                {row.canRetry && canManage && <RetryButton nodeId={nodeId} />}
            </div>
            {canManage && (
                <Button
                    variant={'ghost'}
                    size={'sm'}
                    type={'button'}
                    className={'-my-1'}
                    onClick={() => onEdit(editorFor[row.path])}
                >
                    <Trans>Change</Trans>
                </Button>
            )}
        </CardRow>
    )
}

const saved = () => toast.add({ title: t`Connectivity saved`, type: 'success' })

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
            ? connectivity.agentPublicUrl
            : connectivity.agentPanelUrlOverride) ?? ''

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
            setFormError(form, e, t`Couldn’t save the change.`)
        }
    }

    return (
        <ResponsiveDialogContent>
            <ResponsiveDialogHeader>
                <ResponsiveDialogTitle>
                    {isAgent
                        ? t`Agent address`
                        : t`Panel address for this node`}
                </ResponsiveDialogTitle>
                <ResponsiveDialogDescription>
                    {isAgent
                        ? t`Only for a proxy in front of Anchor, with a certificate from a public certificate authority. Leave blank to use the node’s address on port 2115. To reach the node over a VPN, change the address in the node’s settings.`
                        : t`Where this node’s agent reaches the panel. Leave blank to use the panel URL from Anchor settings.`}
                </ResponsiveDialogDescription>
            </ResponsiveDialogHeader>
            <Form {...form}>
                <form noValidate onSubmit={form.handleSubmit(submit)}>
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
                                    <Trans>Cancel</Trans>
                                </Button>
                            }
                        />
                        <FormButton>
                            <Trans>Save</Trans>
                        </FormButton>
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
    const relayName = defaultRelayName && isolate(defaultRelayName)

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
            setFormError(form, e, t`Couldn’t save the change.`)
        }
    }

    return (
        <ResponsiveDialogContent>
            <ResponsiveDialogHeader>
                <ResponsiveDialogTitle>
                    <Trans>Console relay</Trans>
                </ResponsiveDialogTitle>
                <ResponsiveDialogDescription>
                    <Trans>
                        Browsers open this node’s consoles through the relay.
                    </Trans>
                </ResponsiveDialogDescription>
            </ResponsiveDialogHeader>
            <Form {...form}>
                <form noValidate onSubmit={form.handleSubmit(submit)}>
                    <ResponsiveDialogBody>
                        <SelectForm
                            name={'relayId'}
                            label={t`Relay`}
                            items={[
                                {
                                    value: 'default',
                                    label: relayName
                                        ? t`Panel default (${relayName})`
                                        : t`Panel default (none set)`,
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
                                    <Trans>Cancel</Trans>
                                </Button>
                            }
                        />
                        <FormButton>
                            <Trans>Save</Trans>
                        </FormButton>
                    </ResponsiveDialogFooter>
                </form>
            </Form>
        </ResponsiveDialogContent>
    )
}

/**
 * Each way traffic moves between the panel, this node and a browser: a
 * diagram of the paths with a lock on each one that works, then the address
 * each uses and the one place to change it. An address entered for this node
 * rather than worked out by the panel is marked Custom.
 */
const ConnectivityCard = ({
    nodeId,
    className,
}: {
    nodeId: number
    className?: string
}) => {
    const { data: connectivity } = useNodeConnectivity(nodeId)
    const { data: relays } = useRelays({ perPage: 100 })
    const [editor, setEditor] = useState<Editor | null>(null)

    const defaultRelayName =
        relays?.items.find(relay => relay.isDefault)?.name ?? null

    return (
        <Card className={className}>
            <CardHeader>
                <CardTitle>
                    <Trans>Connectivity</Trans>
                </CardTitle>
            </CardHeader>
            {connectivity ? (
                <CardContent
                    variant={'flush'}
                    className={'@container flex flex-col overflow-clip'}
                >
                    <Diagram connectivity={connectivity} />
                    <div
                        className={cn(
                            cardContentVariants({ variant: 'rows' }),
                            'shadow-[inset_0_1px_0_var(--hairline)]'
                        )}
                    >
                        {order
                            .map(path =>
                                connectivity.rows.find(row => row.path === path)
                            )
                            // Without an agent there are no paths.
                            .filter(row => row !== undefined)
                            .filter(row => row.state !== 'off')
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
                                    <Trans>Anchor agent</Trans>
                                </span>
                                <span className={'flex items-center gap-2'}>
                                    <StatusDot tone={'neutral'}>
                                        <Trans>Not installed</Trans>
                                    </StatusDot>
                                    {/* The enrollment command is on the
                                        node's Settings page. */}
                                    <Can permission='nodes.manage'>
                                        <Button
                                            variant={'ghost'}
                                            size={'sm'}
                                            className={'-my-1'}
                                            asChild
                                        >
                                            <Link
                                                to={
                                                    '/admin/nodes/$nodeId/settings'
                                                }
                                                params={{
                                                    nodeId: String(nodeId),
                                                }}
                                            >
                                                <Trans>Install</Trans>
                                            </Link>
                                        </Button>
                                    </Can>
                                </span>
                            </CardRow>
                        )}
                    </div>
                </CardContent>
            ) : (
                <CardContent>
                    <Skeleton className={'h-72 w-full'} />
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
