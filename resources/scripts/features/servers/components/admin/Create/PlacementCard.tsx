import NodeMark from '@/features/nodes/components/NodeMark.tsx'
import { cn } from '@/utils'
import { listSeparator } from '@/utils/list.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCheck, IconSelector } from '@tabler/icons-react'
import { useEffect, useState } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { Badge } from '@/components/ui/Badge.tsx'
import { CommandItem } from '@/components/ui/Command'
import {
    fieldInvalidWithin,
    fieldSurface,
    fieldTransition,
} from '@/components/ui/Field/field-styles.ts'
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
import { LinearProgressBar } from '@/components/ui/Progress'
import { useHoldDialogDismiss } from '@/components/ui/ResponsiveDialog'

import { formatGib, pickNode } from './form'
import {
    NodeList,
    NodeTags,
    allocatedPercent,
    useChangeNode,
    useNodeOptions,
} from './pickers/NodePicker'
import { describeAddressChoice } from './steps/use-step-summary'

const GIB = 1024 * 1024 * 1024

/** Addresses the server is given at creation, from the bridge's pool. */
const describeAddresses = (ipv4: unknown, ipv6: unknown) => {
    const parts = [
        Number(ipv4) > 0 && `${Number(ipv4)} IPv4`,
        Number(ipv6) > 0 && `${Number(ipv6)} IPv6`,
    ].filter(Boolean)

    return parts.join(listSeparator())
}

/**
 * Where the quick dialog's server lands (NewServerQuick board, "Placement"):
 * the node as a tile with its tags, then what it does to the node.
 *
 * The node is the panel's own pick until one is chosen here: the same rule
 * ServerPlacementResolver applies (reachable, room for the vCPU and memory,
 * emptiest first), worked out from the node list, and marked Auto. Picking it
 * here rather than leaving it to the request is what lets the card name the
 * node and its memory before anything is created. The storage and the bridge
 * are left to the panel, which picks them from the node's live free space,
 * so the card shows the memory meter and the address count and nothing it
 * can't know in advance.
 */
const PlacementCard = () => {
    const { t } = useLingui()
    const [
        nodeId,
        nodeAuto,
        nodeTags,
        cpu,
        memory,
        ipv4,
        ipv6,
        addressMode,
        picked,
    ] = useWatch({
        name: [
            'nodeId',
            'nodeAuto',
            'nodeTags',
            'cpu',
            'memory',
            'addressesIpv4Count',
            'addressesIpv6Count',
            'addressMode',
            'addresses',
        ],
    })
    const { clearErrors } = useFormContext()
    const { data, isLoading } = useNodeOptions()
    const nodes = data?.items ?? []
    const changeNode = useChangeNode()
    const [open, setOpen] = useState(false)

    useHoldDialogDismiss(open)

    const adding = Math.round((Number(memory) || 0) * 1024) * 1024 * 1024
    const autoPick = data
        ? pickNode(nodes, Number(cpu) || 1, adding, nodeTags ?? [])
        : null

    // Follow the size while the pick is the panel's: a bigger preset can move
    // the server to a node with more room.
    useEffect(() => {
        if (!data || nodeAuto === false) return

        const next = autoPick ? String(autoPick.id) : ''
        if (next !== nodeId) {
            changeNode(autoPick, true)
            clearErrors('nodeId')
        }
    }, [data, nodeAuto, autoPick, nodeId, changeNode, clearErrors])

    const wantedTags = ((nodeTags ?? []) as string[]).join(', ')
    const node = nodes.find(item => String(item.id) === nodeId)
    const now = node ? allocatedPercent(node) : 0
    const after = node ? allocatedPercent(node, adding) : 0
    const over = after > 100

    return (
        <FormField
            name={'nodeId'}
            render={({ field }) => (
                <FormItem>
                    <FormLabel>
                        <Trans>Placement</Trans>
                    </FormLabel>
                    <div
                        className={cn(
                            fieldSurface,
                            fieldTransition,
                            fieldInvalidWithin,
                            'flex flex-col',
                            'has-focus-visible:shadow-focus has-data-popup-open:shadow-focus'
                        )}
                    >
                        <Popover open={open} onOpenChange={setOpen}>
                            <FormControl>
                                <PopoverTrigger
                                    render={
                                        <button
                                            ref={field.ref}
                                            type={'button'}
                                            className={
                                                'rounded-control flex h-11 w-full min-w-0 cursor-default items-center gap-2.5 px-2.5 text-left outline-none'
                                            }
                                        >
                                            <NodeMark size={'md'} />
                                            {node ? (
                                                <>
                                                    <span
                                                        className={
                                                            'text-foreground truncate font-medium'
                                                        }
                                                    >
                                                        {node.displayName}
                                                    </span>
                                                    <NodeTags
                                                        tags={node.tags}
                                                    />
                                                </>
                                            ) : (
                                                <span
                                                    className={
                                                        'text-faint truncate'
                                                    }
                                                >
                                                    {isLoading
                                                        ? t`Finding a node`
                                                        : data && wantedTags
                                                          ? nodes.some(item =>
                                                                nodeTags.every(
                                                                    (
                                                                        tag: string
                                                                    ) =>
                                                                        item.tags.includes(
                                                                            tag
                                                                        )
                                                                )
                                                            )
                                                              ? t`No node tagged ${wantedTags} has room`
                                                              : t`No node is tagged ${wantedTags}`
                                                          : t`Select a node`}
                                                </span>
                                            )}
                                            <span className={'flex-1'} />
                                            {node && nodeAuto !== false && (
                                                <Badge variant={'neutral'}>
                                                    <Trans>Auto</Trans>
                                                </Badge>
                                            )}
                                            <IconSelector
                                                aria-hidden
                                                className={
                                                    'text-faint size-3.5 shrink-0'
                                                }
                                                stroke={2}
                                            />
                                        </button>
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
                                    value={nodeAuto === false ? nodeId : ''}
                                    onPick={picked => {
                                        changeNode(picked, false)
                                        setOpen(false)
                                    }}
                                    before={
                                        <CommandItem
                                            value={'auto'}
                                            keywords={[t`Auto`]}
                                            onSelect={() => {
                                                changeNode(autoPick, true)
                                                setOpen(false)
                                            }}
                                        >
                                            <span className={'font-medium'}>
                                                <Trans>Auto</Trans>
                                            </span>
                                            <NodeTags
                                                tags={nodeTags ?? []}
                                                max={2}
                                            />
                                            <span className={'flex-1'} />
                                            {autoPick && (
                                                <span
                                                    className={
                                                        'text-hint text-muted-foreground truncate'
                                                    }
                                                >
                                                    {autoPick.displayName}
                                                </span>
                                            )}
                                            <IconCheck
                                                aria-hidden
                                                className={
                                                    nodeAuto !== false
                                                        ? 'opacity-100'
                                                        : 'opacity-0'
                                                }
                                            />
                                        </CommandItem>
                                    }
                                />
                            </PopoverContent>
                        </Popover>
                        {node && (
                            <div
                                className={
                                    'border-hairline grid grid-cols-2 border-t'
                                }
                            >
                                <div
                                    className={
                                        'flex min-w-0 flex-col px-3 pt-2 pb-2.5'
                                    }
                                >
                                    <div
                                        className={
                                            'text-hint text-muted-foreground flex items-baseline justify-between gap-2'
                                        }
                                    >
                                        <span>
                                            <Trans>Memory</Trans>
                                        </span>
                                        <span className={'tabular-nums'}>
                                            <span className={'text-faint'}>
                                                +{formatGib(adding / GIB)}
                                            </span>{' '}
                                            <span
                                                className={cn(
                                                    'font-medium',
                                                    over
                                                        ? 'text-danger-text'
                                                        : 'text-foreground'
                                                )}
                                            >
                                                {after}%
                                            </span>
                                        </span>
                                    </div>
                                    <div className={'flex h-5 items-center'}>
                                        <LinearProgressBar
                                            aria-label={t`Memory allocated`}
                                            value={now}
                                            projectedValue={after}
                                            indicatorClassName={
                                                over
                                                    ? 'bg-danger'
                                                    : 'bg-chart-memory'
                                            }
                                        />
                                    </div>
                                </div>
                                <div
                                    className={
                                        'border-hairline flex min-w-0 flex-col border-l px-3 pt-2 pb-2.5'
                                    }
                                >
                                    <span
                                        className={
                                            'text-hint text-muted-foreground'
                                        }
                                    >
                                        <Trans>Addresses</Trans>
                                    </span>
                                    <span
                                        className={
                                            'text-foreground truncate font-medium tabular-nums'
                                        }
                                    >
                                        {(addressMode === 'manual'
                                            ? describeAddressChoice({
                                                  addressMode,
                                                  addresses: picked,
                                              })
                                            : describeAddresses(ipv4, ipv6)) ||
                                            t`None`}
                                    </span>
                                </div>
                            </div>
                        )}
                    </div>
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

export default PlacementCard
