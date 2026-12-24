import { getServers } from '@/features/servers/admin/api.ts'
import { isolate } from '@/utils/bidi.ts'
import { useLingui } from '@lingui/react/macro'
import { useDebouncedValue } from '@mantine/hooks'
import { IconCheck, IconPlus, IconX } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { useController } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/Command'
import { useHoldDialogDismiss } from '@/components/ui/Dialog/dismissal.ts'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'
import Spinner from '@/components/ui/Spinner.tsx'

import type { FirewallPolicyForm, FirewallPolicyServer } from '../api.ts'

/**
 * The servers a policy skips, picked by searching the server list. An admin
 * lifts a policy for one server here, such as one cleared to send mail.
 */
const ExemptServersField = () => {
    const { t } = useLingui()
    const { field } = useController<FirewallPolicyForm, 'exemptServers'>({
        name: 'exemptServers',
    })
    const [open, setOpen] = useState(false)
    const [query, setQuery] = useState('')
    const [search] = useDebouncedValue(query, 300)

    useHoldDialogDismiss(open)

    const { data, isLoading } = useQuery({
        queryKey: ['admin', 'servers', 'exempt-picker', search],
        queryFn: () =>
            getServers({ page: 1, perPage: 20, filters: { '*': search } }),
        enabled: open,
    })

    const selected: FirewallPolicyServer[] = field.value ?? []
    const isSelected = (uuid: string) =>
        selected.some(server => server.uuid === uuid)

    const toggle = (server: FirewallPolicyServer) =>
        field.onChange(
            isSelected(server.uuid)
                ? selected.filter(item => item.uuid !== server.uuid)
                : [...selected, server]
        )

    const removeLabel = (server: FirewallPolicyServer) => {
        const name = isolate(server.name)

        return t`Remove ${name}`
    }

    return (
        <fieldset className='flex min-w-0 flex-col gap-2'>
            <legend className='text-hint text-foreground mb-1.5 font-medium'>
                {t`Exempt servers`}
            </legend>
            {selected.length > 0 && (
                <ul className='flex flex-wrap gap-1.5'>
                    {selected.map(server => (
                        <li
                            key={server.uuid}
                            className='bg-hover text-foreground flex h-7 items-center gap-1 rounded-[7px] pr-1 pl-2.5 text-sm'
                        >
                            <span className='max-w-56 truncate'>
                                {server.name}
                            </span>
                            <button
                                type='button'
                                className='text-faint hover:text-foreground grid size-5 place-items-center rounded-[5px]'
                                aria-label={removeLabel(server)}
                                onClick={() => toggle(server)}
                            >
                                <IconX className='size-3.5' stroke={2} />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            <Popover open={open} onOpenChange={setOpen}>
                <PopoverTrigger asChild>
                    <Button
                        type='button'
                        variant='outline'
                        size='sm'
                        className='self-start'
                    >
                        <IconPlus className='size-4' />
                        {t`Add server`}
                    </Button>
                </PopoverTrigger>
                <PopoverContent className='w-80 p-0' align='start'>
                    <Command shouldFilter={false}>
                        <CommandInput
                            value={query}
                            onValueChange={setQuery}
                            placeholder={t`Search servers`}
                            aria-label={t`Search servers`}
                        />
                        <CommandList className='max-h-72'>
                            {isLoading ? (
                                <div className='grid place-items-center py-4'>
                                    <Spinner className='size-5' />
                                </div>
                            ) : (
                                <CommandEmpty>{t`No servers found`}</CommandEmpty>
                            )}
                            <CommandGroup>
                                {data?.items.map(server => (
                                    <CommandItem
                                        key={server.uuid}
                                        value={server.uuid}
                                        onSelect={() =>
                                            toggle({
                                                uuid: server.uuid,
                                                name: server.name,
                                                hostname: server.hostname,
                                            })
                                        }
                                    >
                                        <span className='flex min-w-0 grow flex-col'>
                                            <span className='truncate'>
                                                {server.name}
                                            </span>
                                            <span className='text-hint text-muted-foreground truncate'>
                                                {server.hostname}
                                            </span>
                                        </span>
                                        <IconCheck
                                            className={
                                                isSelected(server.uuid)
                                                    ? 'shrink-0 opacity-100'
                                                    : 'shrink-0 opacity-0'
                                            }
                                        />
                                    </CommandItem>
                                ))}
                            </CommandGroup>
                        </CommandList>
                    </Command>
                </PopoverContent>
            </Popover>
        </fieldset>
    )
}

export default ExemptServersField
