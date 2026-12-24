import NodeMark from '@/features/nodes/components/NodeMark.tsx'
import { cn } from '@/utils'
import { listSeparator } from '@/utils/list.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCheck, IconSelector } from '@tabler/icons-react'
import { useEffect, useState } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { Badge } from '@/components/ui/Badge.tsx'
import { CommandItem } from '@/components/ui/Command'
import { useHoldDialogDismiss } from '@/components/ui/Dialog/dismissal.ts'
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
import { useShownField } from '@/components/ui/Form/shown-fields.ts'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'
import { LinearProgressBar } from '@/components/ui/Progress'

import NetworkCell from './NetworkCell'
import { formatGib } from './form'
import {
    NodeList,
    NodeTags,
    allocatedPercent,
    useChangeNode,
    useNodeOptions,
} from './pickers/NodePicker'
import { describeAddressChoice } from './steps/use-step-summary'
import usePlacement from './use-placement'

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
 * The node is the panel's own pick until one is chosen here, and marked Auto.
 * Asking the panel for it here rather than leaving it to the request is what
 * lets the card name the node, its memory and the network before anything is
 * created. The storage is left to the panel, which picks it from the node's
 * live free space.
 */
const PlacementCard = () => {
    const { t } = useLingui()
    const [
        nodeId,
        nodeAuto,
        nodeTags,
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
            'memory',
            'addressesIpv4Count',
            'addressesIpv6Count',
            'addressMode',
            'addresses',
        ],
    })
    const { clearErrors, formState } = useFormContext()
    const { data, isLoading } = useNodeOptions()
    const nodes = data?.items ?? []
    const {
        data: placement,
        network,
        question,
        isPlaceholderData,
    } = usePlacement()
    const changeNode = useChangeNode()
    const [open, setOpen] = useState(false)

    useHoldDialogDismiss(open)
    // Its message shows under the card, whether or not there's a choice.
    useShownField('vlanTag')

    const adding = Math.round((Number(memory) || 0) * 1024) * 1024 * 1024
    const autoPick =
        nodeAuto === false || !placement
            ? null
            : (nodes.find(item => item.id === placement.nodeId) ?? null)

    // Follow the size while the pick is the panel's: a bigger preset can move
    // the server to a node with more room.
    useEffect(() => {
        if (!data || !placement || isPlaceholderData || nodeAuto === false)
            return

        const next = autoPick ? String(autoPick.id) : ''
        if (next !== nodeId) {
            changeNode(autoPick, true)
            clearErrors('nodeId')
        }
    }, [
        data,
        placement,
        isPlaceholderData,
        nodeAuto,
        autoPick,
        nodeId,
        changeNode,
        clearErrors,
    ])

    const node = nodes.find(item => String(item.id) === nodeId)
    const now = node ? allocatedPercent(node) : 0
    const after = node ? allocatedPercent(node, adding) : 0
    const over = after > 100
    // What the panel can't solve by itself, said before the form is sent.
    const problem =
        placement && placement.problem !== 'network_not_chosen'
            ? placement.message
            : null
    const networkError = formState.errors.vlanTag?.message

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
                                                        'text-faint flex-1 truncate'
                                                    }
                                                >
                                                    {nodeAuto !== false &&
                                                    !placement
                                                        ? t`Finding a node`
                                                        : t`Select a node`}
                                                </span>
                                            )}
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
                                className={
                                    'w-(--anchor-width) min-w-[min(26rem,calc(100vw-2rem))]'
                                }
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
                                    'border-hairline grid grid-cols-2 border-t sm:grid-cols-[1fr_0.7fr_1.2fr]'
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
                                {placement && (
                                    <NetworkCell
                                        placement={placement}
                                        network={network}
                                        counts={question}
                                        className={
                                            'border-hairline rounded-b-control col-span-2 border-t px-3 pt-2 pb-2.5 sm:col-span-1 sm:rounded-bl-none sm:border-t-0 sm:border-l'
                                        }
                                    />
                                )}
                            </div>
                        )}
                    </div>
                    {problem && !formState.errors.nodeId && !networkError ? (
                        <p
                            role={'alert'}
                            className={'text-hint text-danger-text'}
                        >
                            {problem}
                        </p>
                    ) : (
                        <FormMessage />
                    )}
                    {networkError && (
                        <p
                            role={'alert'}
                            className={'text-hint text-danger-text'}
                        >
                            {String(networkError)}
                        </p>
                    )}
                </FormItem>
            )}
        />
    )
}

export default PlacementCard
