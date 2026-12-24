import {
    CUSTOM_MACRO,
    type FirewallMacro,
} from '@/features/servers/firewall/api.ts'
import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import { IconCheck, IconChevronDown } from '@tabler/icons-react'
import { useId, useState } from 'react'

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
    FormControl,
    FormDescription,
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

/** What most rules are for, by the names Proxmox gives them. */
const COMMON = [
    'SSH',
    'HTTP',
    'HTTPS',
    'Ping',
    'DNS',
    'MySQL',
    'PostgreSQL',
    'MSSQL',
    'RDP',
]

interface Props {
    macros: FirewallMacro[]
    /** After a pick, to set up the fields that go with it. */
    onPick: (macro: string) => void
}

interface Option {
    value: string
    label: string
    description?: string | null
}

/** The services Proxmox has presets for, with a search and the common ones first. */
const ServiceField = ({ macros, onPick }: Props) => {
    const { t } = useLingui()
    const [open, setOpen] = useState(false)
    const listId = useId()

    // The list portals out of the dialog, so the click that closes it would
    // otherwise close the dialog too.
    useHoldDialogDismiss(open)

    const options = macros.map(
        ({ name, description }): Option => ({
            value: name,
            label: name,
            description,
        })
    )
    const groups: { heading?: string; options: Option[] }[] = [
        {
            options: [
                { value: '', label: t`Any traffic` },
                { value: CUSTOM_MACRO, label: t`Custom protocol and port` },
            ],
        },
        {
            heading: t`Common`,
            options: COMMON.flatMap(
                name => options.find(option => option.value === name) ?? []
            ),
        },
        {
            heading: t`All services`,
            // Proxmox returns them in no order.
            options: options
                .filter(({ value }) => !COMMON.includes(value))
                .sort((a, b) => a.label.localeCompare(b.label)),
        },
    ]
    const all = groups.flatMap(group => group.options)

    return (
        <FormField
            name='macro'
            render={({ field, formState }) => (
                <FormItem>
                    <FormLabel>{t`Service`}</FormLabel>
                    <Popover
                        open={open}
                        onOpenChange={next =>
                            setOpen(next && !formState.isSubmitting)
                        }
                    >
                        <FormControl>
                            <PopoverTrigger asChild>
                                <Button
                                    type='button'
                                    variant='outline'
                                    role='combobox'
                                    aria-expanded={open}
                                    aria-controls={listId}
                                    className='hover:bg-card dark:bg-input/30 dark:hover:bg-input/30 h-9 w-full justify-between px-3 text-left font-normal'
                                >
                                    <span className='truncate'>
                                        {all.find(
                                            ({ value }) => value === field.value
                                        )?.label ?? field.value}
                                    </span>
                                    <IconChevronDown className='text-faint size-4' />
                                </Button>
                            </PopoverTrigger>
                        </FormControl>
                        <PopoverContent
                            id={listId}
                            align='start'
                            className='w-(--anchor-width) p-0'
                        >
                            <Command>
                                <CommandInput
                                    placeholder={t`Search services`}
                                    aria-label={t`Search services`}
                                />
                                <CommandList className='max-h-72'>
                                    <CommandEmpty>
                                        {t`No services found. Choose Custom protocol and port.`}
                                    </CommandEmpty>
                                    {groups.map(
                                        ({ heading, options }, i) =>
                                            options.length > 0 && (
                                                <CommandGroup
                                                    key={i}
                                                    heading={heading}
                                                >
                                                    {options.map(option => (
                                                        <CommandItem
                                                            key={option.value}
                                                            value={option.label}
                                                            keywords={
                                                                option.description
                                                                    ? [
                                                                          option.description,
                                                                      ]
                                                                    : undefined
                                                            }
                                                            onSelect={() => {
                                                                field.onChange(
                                                                    option.value
                                                                )
                                                                onPick(
                                                                    option.value
                                                                )
                                                                setOpen(false)
                                                            }}
                                                        >
                                                            <span className='shrink-0'>
                                                                {option.label}
                                                            </span>
                                                            <span className='text-muted-foreground min-w-0 flex-1 truncate'>
                                                                {
                                                                    option.description
                                                                }
                                                            </span>
                                                            <IconCheck
                                                                className={cn(
                                                                    'size-4',
                                                                    option.value !==
                                                                        field.value &&
                                                                        'invisible'
                                                                )}
                                                            />
                                                        </CommandItem>
                                                    ))}
                                                </CommandGroup>
                                            )
                                    )}
                                </CommandList>
                            </Command>
                        </PopoverContent>
                    </Popover>
                    <FormDescription>
                        {t`A preset fills in the protocol and ports.`}
                    </FormDescription>
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

export default ServiceField
