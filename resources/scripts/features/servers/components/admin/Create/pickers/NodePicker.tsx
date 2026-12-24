import { useNodes } from '@/features/nodes/api.ts'
import NodeMark from '@/features/nodes/components/NodeMark.tsx'
import { Node } from '@/types/node.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCheck } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'
import { ReactNode, useCallback, useState } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { Tag } from '@/components/ui/Badge.tsx'
import {
    Command,
    CommandEmpty,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/Command'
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
import { useHoldDialogDismiss } from '@/components/ui/ResponsiveDialog'
import { StatusDot } from '@/components/ui/Status'

import { nodeMemoryCeiling } from '../form'
import PickerTrigger from './PickerTrigger'

/** Every node the picker can offer. The list endpoint caps a page at 100. */
export const useNodeOptions = () => useNodes({ perPage: 100 })

/** A node's tags as outlined pills, beside its name. */
export const NodeTags = ({
    tags,
    max = 3,
}: {
    tags: string[]
    max?: number
}) =>
    tags.length > 0 ? (
        <span
            className={'flex min-w-0 shrink items-center gap-1 overflow-hidden'}
        >
            {tags.slice(0, max).map(tag => (
                <Tag key={tag} className={'text-muted-foreground'}>
                    {tag}
                </Tag>
            ))}
            {tags.length > max && (
                <span className={'text-meta text-faint'}>
                    +{tags.length - max}
                </span>
            )}
        </span>
    ) : null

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
                            <Link
                                to={'/admin/nodes/create'}
                                className={
                                    'text-foreground underline underline-offset-4'
                                }
                            >
                                <Trans>Add a node</Trans>
                            </Link>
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
                            <span className={'truncate font-medium'}>
                                {node.displayName}
                            </span>
                            <NodeTags tags={node.tags} max={2} />
                            <span className={'flex-1'} />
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
const NodePicker = () => {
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
                                                    <NodeTags
                                                        tags={selected.tags}
                                                        max={2}
                                                    />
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
                            className={'w-(--anchor-width) min-w-80'}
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
