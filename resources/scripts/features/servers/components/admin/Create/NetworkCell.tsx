import type {
    ServerNetwork,
    ServerPlacement,
} from '@/features/servers/placement/api.ts'
import {
    networkFree,
    networkLabel,
} from '@/features/servers/placement/network-label.ts'
import { cn } from '@/utils'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCheck, IconSelector } from '@tabler/icons-react'
import { useState } from 'react'
import { useFormContext } from 'react-hook-form'

import { Command, CommandItem, CommandList } from '@/components/ui/Command'
import { useHoldDialogDismiss } from '@/components/ui/Dialog/dismissal.ts'
import { FormControl, FormField } from '@/components/ui/Form'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'

interface Props {
    placement: ServerPlacement
    network: ServerNetwork | null
    counts: { ipv4Count: number; ipv6Count: number }
    className?: string
}

/**
 * The network the server's addresses come from, in the placement card. The
 * panel's pick while there's only one with enough free addresses, and a
 * picker when there are more.
 */
const NetworkCell = ({ placement, network, counts, className }: Props) => {
    const { t } = useLingui()
    const { setValue, clearErrors } = useFormContext()
    const [open, setOpen] = useState(false)

    useHoldDialogDismiss(open)

    const { networks, problem } = placement
    const free = network ? networkFree(network, counts) : null
    const isChoice =
        networks.filter(({ hasEnough }) => hasEnough).length > 1 ||
        // One chosen by hand that has run out.
        (network?.hasEnough === false &&
            networks.some(({ hasEnough }) => hasEnough))
    const bridges = new Set(networks.map(item => item.networkInterfaceId)).size

    const label = (
        <span className={'text-hint text-muted-foreground'}>
            <Trans>Network</Trans>
        </span>
    )
    const value = network ? (
        <span
            className={cn(
                'truncate font-medium tabular-nums',
                network.hasEnough ? 'text-foreground' : 'text-danger-text'
            )}
        >
            {[networkLabel(network), free].filter(Boolean).join(' · ')}
        </span>
    ) : problem === 'network_not_chosen' ? (
        <span className={'text-faint truncate'}>
            <Trans>Choose a network</Trans>
        </span>
    ) : (
        <span className={'text-danger-text truncate'}>
            {problem === 'no_network' ? t`None` : t`No free addresses`}
        </span>
    )

    if (!isChoice) {
        return (
            <div className={cn('flex min-w-0 flex-col', className)}>
                {label}
                {value}
            </div>
        )
    }

    return (
        <FormField
            name={'vlanTag'}
            render={({ field }) => (
                <Popover open={open} onOpenChange={setOpen}>
                    <FormControl>
                        <PopoverTrigger
                            render={
                                <button
                                    ref={field.ref}
                                    type={'button'}
                                    className={cn(
                                        'hover:bg-hover data-popup-open:bg-hover flex min-w-0 cursor-default flex-col text-left outline-none',
                                        className
                                    )}
                                >
                                    {label}
                                    <span
                                        className={
                                            'flex w-full min-w-0 items-center justify-between gap-1'
                                        }
                                    >
                                        {value}
                                        <IconSelector
                                            aria-hidden
                                            className={
                                                'text-faint size-3.5 shrink-0'
                                            }
                                            stroke={2}
                                        />
                                    </span>
                                </button>
                            }
                        />
                    </FormControl>
                    <PopoverContent align={'end'} className={'w-64'}>
                        <Command>
                            <CommandList aria-label={t`Networks`}>
                                {networks.map(item => {
                                    const isCurrent =
                                        item.networkInterfaceId ===
                                            network?.networkInterfaceId &&
                                        item.vlanTag === network.vlanTag

                                    return (
                                        <CommandItem
                                            key={`${item.networkInterfaceId}:${item.vlanTag}`}
                                            value={`${item.networkInterfaceId}:${item.vlanTag}`}
                                            disabled={!item.hasEnough}
                                            onSelect={() => {
                                                setValue(
                                                    'networkInterfaceId',
                                                    String(
                                                        item.networkInterfaceId
                                                    ),
                                                    { shouldDirty: true }
                                                )
                                                setValue(
                                                    'vlanTag',
                                                    item.vlanTag ?? '',
                                                    { shouldDirty: true }
                                                )
                                                clearErrors([
                                                    'vlanTag',
                                                    'nodeId',
                                                ])
                                                setOpen(false)
                                            }}
                                        >
                                            <span
                                                className={
                                                    'shrink-0 font-medium'
                                                }
                                            >
                                                {networkLabel(item)}
                                            </span>
                                            <span
                                                className={
                                                    'text-hint text-muted-foreground min-w-0 flex-1 truncate'
                                                }
                                            >
                                                {item.vlanName ??
                                                    (bridges > 1 &&
                                                    item.effectiveVlanTag !==
                                                        null
                                                        ? item.networkInterfaceName
                                                        : null)}
                                            </span>
                                            <span
                                                className={
                                                    'text-hint text-muted-foreground shrink-0 tabular-nums'
                                                }
                                            >
                                                {networkFree(item, counts)}
                                            </span>
                                            <IconCheck
                                                aria-hidden
                                                className={
                                                    isCurrent
                                                        ? 'opacity-100'
                                                        : 'opacity-0'
                                                }
                                            />
                                        </CommandItem>
                                    )
                                })}
                            </CommandList>
                        </Command>
                    </PopoverContent>
                </Popover>
            )}
        />
    )
}

export default NetworkCell
