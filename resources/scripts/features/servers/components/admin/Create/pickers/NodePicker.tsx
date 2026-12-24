import Can from '@/features/auth/components/Can.tsx'
import { useNodes } from '@/features/nodes/api.ts'
import NodeMark from '@/features/nodes/components/NodeMark.tsx'
import { Node } from '@/types/node.ts'
import { cn } from '@/utils'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCheck } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'
import {
    ReactNode,
    useCallback,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { Tag } from '@/components/ui/Badge.tsx'
import {
    Command,
    CommandEmpty,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/Command'
import { useHoldDialogDismiss } from '@/components/ui/Dialog/dismissal.ts'
import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'
import { StatusDot } from '@/components/ui/Status'

import { nodeMemoryCeiling } from '../form'
import PickerTrigger from './PickerTrigger'

/** Every node the picker can offer. The list endpoint caps a page at 100. */
export const useNodeOptions = () => useNodes({ perPage: 100 })

/** Room kept for "+2" while some tags are left out. */
const MORE_WIDTH = 24
const GAP = 4

/**
 * A node's tags as outlined pills, in whatever width its name leaves: the ones
 * that don't fit become "+2". Nodes in one region differ in their names, not
 * their tags, so the name is never cut to make room for these.
 *
 * It grows to fill the row, so it is also the space between the name and what
 * sits at the row's end.
 */
export const NodeTags = ({
    tags,
    max = 3,
}: {
    tags: string[]
    max?: number
}) => {
    const ref = useRef<HTMLSpanElement>(null)
    const [count, setCount] = useState(max)

    useLayoutEffect(() => {
        const row = ref.current
        if (!row) return

        const measure = () => {
            const pills = [
                ...row.querySelectorAll<HTMLElement>('[data-node-tag]'),
            ]
            let used = 0
            let fits = 0

            for (const [index, pill] of pills.entries()) {
                used += pill.offsetWidth + (index > 0 ? GAP : 0)
                const isLast = index === tags.length - 1

                if (used + (isLast ? 0 : GAP + MORE_WIDTH) > row.clientWidth)
                    break
                fits = index + 1
            }

            setCount(fits)
        }

        measure()
        const observer = new ResizeObserver(measure)
        observer.observe(row)

        return () => observer.disconnect()
    }, [tags, max])

    const left = tags.length - Math.min(count, max)

    return (
        <span
            ref={ref}
            className={
                'relative flex min-w-0 grow basis-0 items-center gap-1 overflow-hidden'
            }
        >
            {tags.slice(0, max).map((tag, index) => (
                <Tag
                    key={tag}
                    data-node-tag={''}
                    className={cn(
                        'text-muted-foreground shrink-0',
                        // Kept in place so it can still be measured.
                        index >= count && 'invisible absolute'
                    )}
                >
                    {tag}
                </Tag>
            ))}
            {left > 0 && (
                <span
                    className={'text-meta text-faint shrink-0'}
                    title={tags.slice(-left).join(', ')}
                >
                    +{left}
                </span>
            )}
        </span>
    )
}

/** Memory already allocated on the node, as a share of what it can hand out. */
export const allocatedPercent = (node: Node, adding = 0) => {
    const ceiling = nodeMemoryCeiling(node)

    return ceiling > 0
        ? Math.round(((node.memoryAllocated + adding) / ceiling) * 100)
        : 0
}

interface NodeListProps {
    nodes: Node[]
    isLoading?: boolean
    value: string
    onPick: (node: Node) => void
    /** Rows above the nodes, such as the placement card's Auto. */
    before?: ReactNode
}

/** The search and list inside a node picker's popover. */
export const NodeList = ({
    nodes,
    isLoading,
    value,
    onPick,
    before,
}: NodeListProps) => {
    const { t } = useLingui()

    return (
        <Command>
            <CommandInput placeholder={t`Search nodes`} />
            <CommandList className={'max-h-[244px]'}>
                {!isLoading && (
                    <CommandEmpty>
                        {nodes.length > 0 ? (
                            <Trans>No nodes found</Trans>
                        ) : (
                            <Can
                                permission='anchors.manage'
                                fallback={<Trans>No nodes</Trans>}
                            >
                                <Link
                                    to={'/admin/nodes/create'}
                                    className={
                                        'text-foreground underline underline-offset-4'
                                    }
                                >
                                    <Trans>Add a node</Trans>
                                </Link>
                            </Can>
                        )}
                    </CommandEmpty>
                )}
                {before}
                {nodes.map(node => {
                    const percent = allocatedPercent(node)

                    return (
                        <CommandItem
                            key={node.id}
                            value={String(node.id)}
                            keywords={[
                                node.displayName,
                                node.name,
                                node.fqdn,
                                ...node.tags,
                            ]}
                            onSelect={() => onPick(node)}
                        >
                            <NodeMark />
                            {/* Two lines rather than an ellipsis: nodes in
                                one region often differ only at the end. */}
                            <span
                                className={
                                    'line-clamp-2 min-w-0 font-medium wrap-break-word'
                                }
                            >
                                {node.displayName}
                            </span>
                            <NodeTags tags={node.tags} max={2} />
                            {node.status === 'unreachable' ? (
                                <StatusDot
                                    tone={'danger'}
                                    className={'text-hint'}
                                >
                                    <Trans>Unreachable</Trans>
                                </StatusDot>
                            ) : !node.isAcceptingServers ? (
                                <span
                                    className={
                                        'text-hint text-muted-foreground shrink-0'
                                    }
                                >
                                    <Trans>Not taking servers</Trans>
                                </span>
                            ) : (
                                <span
                                    className={
                                        'text-hint text-muted-foreground shrink-0 tabular-nums'
                                    }
                                >
                                    <Trans>{percent}% allocated</Trans>
                                </span>
                            )}
                            <IconCheck
                                aria-hidden
                                className={
                                    value === String(node.id)
                                        ? 'opacity-100'
                                        : 'opacity-0'
                                }
                            />
                        </CommandItem>
                    )
                })}
            </CommandList>
        </Command>
    )
}

/**
 * Point the form at another node. The storage, bridge, VLAN, extra disks and
 * addresses were chosen on the old one, so they go with it.
 */
export const useChangeNode = () => {
    const { setValue, getValues, clearErrors } = useFormContext()

    return useCallback(
        (node: Node | null, auto: boolean) => {
            const next = node ? String(node.id) : ''

            setValue('nodeAuto', auto)
            if (getValues('nodeId') === next) return

            setValue('nodeId', next, { shouldDirty: true })
            setValue('storageId', '')
            setValue('networkInterfaceId', '')
            setValue('vlanTag', '')
            setValue(
                'disks',
                (getValues('disks') ?? []).map((disk: { size: unknown }) => ({
                    ...disk,
                    storageId: '',
                }))
            )
            setValue('addresses', [])
            clearErrors(['nodeId', 'storageId', 'networkInterfaceId'])
        },
        [setValue, getValues, clearErrors]
    )
}

/** The node as a field, on the stepped page. */
const NodePicker = ({
    showTags = true,
}: {
    /** Off where the field is too narrow for its tags. */
    showTags?: boolean
}) => {
    const { t } = useLingui()
    const nodeId = useWatch({ name: 'nodeId' })
    const { data, isLoading } = useNodeOptions()
    const nodes = data?.items ?? []
    const selected = nodes.find(node => String(node.id) === nodeId)
    const changeNode = useChangeNode()
    const [open, setOpen] = useState(false)

    useHoldDialogDismiss(open)

    return (
        <FormField
            name={'nodeId'}
            render={({ field }) => (
                <FormItem>
                    <FormLabel>
                        <Trans>Node</Trans>
                    </FormLabel>
                    <Popover open={open} onOpenChange={setOpen}>
                        <FormControl>
                            <PopoverTrigger
                                render={
                                    <PickerTrigger
                                        ref={field.ref}
                                        onBlur={field.onBlur}
                                        mark={
                                            selected ? <NodeMark /> : undefined
                                        }
                                        title={
                                            selected ? (
                                                <span
                                                    className={
                                                        'flex min-w-0 items-center gap-2'
                                                    }
                                                >
                                                    <span
                                                        className={'truncate'}
                                                    >
                                                        {selected.displayName}
                                                    </span>
                                                    {showTags && (
                                                        <NodeTags
                                                            tags={selected.tags}
                                                            max={2}
                                                        />
                                                    )}
                                                </span>
                                            ) : undefined
                                        }
                                        placeholder={t`Select a node`}
                                    />
                                }
                            />
                        </FormControl>
                        <PopoverContent
                            align={'start'}
                            className={
                                'w-(--anchor-width) min-w-[min(26rem,calc(100vw-2rem))]'
                            }
                        >
                            <NodeList
                                nodes={nodes}
                                isLoading={isLoading}
                                value={nodeId}
                                onPick={node => {
                                    changeNode(node, false)
                                    setOpen(false)
                                }}
                            />
                        </PopoverContent>
                    </Popover>
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

export default NodePicker
