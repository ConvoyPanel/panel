import { describeBuild } from '@/features/servers/components/admin/Create/form.ts'
import PickerTrigger from '@/features/servers/components/admin/Create/pickers/PickerTrigger.tsx'
import { useServerPresets } from '@/features/servers/presets/api.ts'
import {
    applyPresetSettings,
    describePresetSettings,
} from '@/features/servers/presets/form-mapping.ts'
import type { ServerPreset } from '@/types/server-preset'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import { IconCheck } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'
import { useState } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { buttonVariants } from '@/components/ui/Button'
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
    PopoverFooter,
    PopoverTrigger,
} from '@/components/ui/Popover'

/**
 * Start a server from a saved build (Pickers board, "Preset").
 *
 * Closed, it reads the preset's name over the size the form now holds, so the
 * second line stays true after a field is changed by hand. Applying writes
 * only the settings the preset carries; the rest stay as they were.
 */
const PresetPicker = () => {
    const { t } = useLingui()
    const { getValues, setValue } = useFormContext()
    const [presetUuid, cpu, memory, disk, disks] = useWatch({
        name: ['presetUuid', 'cpu', 'memory', 'disk', 'disks'],
    })
    const { data: presets, isLoading } = useServerPresets()
    const [open, setOpen] = useState(false)

    useHoldDialogDismiss(open)

    const selected = presets?.find(preset => preset.uuid === presetUuid)
    const count = presets?.length ?? 0

    const apply = (preset: ServerPreset) => {
        applyPresetSettings(preset.settings, setValue)
        // Its tags take the place of the last preset's, next to the ones
        // typed in, which are on another step.
        const last = selected?.settings.tags ?? []
        const typed = (getValues('tags') as string[]).filter(
            tag => !last.includes(tag)
        )
        setValue(
            'tags',
            [...new Set([...typed, ...(preset.settings.tags ?? [])])],
            { shouldDirty: true }
        )
        setValue('presetUuid', preset.uuid, { shouldDirty: true })
        // A preset that names a node has made the placement choice.
        if (preset.settings.nodeId != null) setValue('nodeAuto', false)
        setOpen(false)
    }

    return (
        <FormField
            name={'presetUuid'}
            render={({ field }) => (
                <FormItem>
                    <FormLabel>
                        <Trans>Preset</Trans>
                    </FormLabel>
                    <Popover open={open} onOpenChange={setOpen}>
                        <FormControl>
                            <PopoverTrigger
                                render={
                                    <PickerTrigger
                                        ref={field.ref}
                                        title={selected?.name}
                                        placeholder={t`No preset`}
                                        summary={describeBuild({
                                            cpu,
                                            memory,
                                            disk,
                                            disks,
                                        })}
                                    />
                                }
                            />
                        </FormControl>
                        <PopoverContent
                            align={'start'}
                            className={'w-(--anchor-width) min-w-80'}
                        >
                            <Command defaultValue={presetUuid || undefined}>
                                <CommandInput placeholder={t`Search presets`} />
                                <CommandList className={'max-h-[260px]'}>
                                    {!isLoading && (
                                        <CommandEmpty>
                                            {count === 0
                                                ? t`No presets`
                                                : t`No presets found`}
                                        </CommandEmpty>
                                    )}
                                    {presets?.map(preset => (
                                        <CommandItem
                                            key={preset.uuid}
                                            value={preset.uuid}
                                            keywords={[
                                                preset.name,
                                                preset.description ?? '',
                                            ]}
                                            onSelect={() => apply(preset)}
                                            className={'py-[7px]'}
                                        >
                                            <span
                                                className={
                                                    'flex min-w-0 flex-1 flex-col'
                                                }
                                            >
                                                <span
                                                    className={
                                                        'flex min-w-0 items-baseline justify-between gap-3'
                                                    }
                                                >
                                                    <span
                                                        className={
                                                            'truncate font-medium'
                                                        }
                                                    >
                                                        {preset.name}
                                                    </span>
                                                    <span
                                                        className={
                                                            'text-hint text-muted-foreground shrink-0 tabular-nums'
                                                        }
                                                    >
                                                        {describePresetSettings(
                                                            preset.settings
                                                        )}
                                                    </span>
                                                </span>
                                                {preset.description && (
                                                    <span
                                                        className={
                                                            'text-hint text-muted-foreground truncate'
                                                        }
                                                    >
                                                        {preset.description}
                                                    </span>
                                                )}
                                            </span>
                                            <IconCheck
                                                aria-hidden
                                                stroke={2.2}
                                                className={
                                                    'size-[15px]! ' +
                                                    (preset.uuid === presetUuid
                                                        ? 'opacity-100'
                                                        : 'opacity-0')
                                                }
                                            />
                                        </CommandItem>
                                    ))}
                                </CommandList>
                                <PopoverFooter>
                                    <span>
                                        <Plural
                                            value={count}
                                            one={'# preset'}
                                            other={'# presets'}
                                        />
                                    </span>
                                    <Link
                                        to={'/admin/server-presets'}
                                        className={buttonVariants({
                                            variant: 'ghost',
                                            size: 'sm',
                                        })}
                                    >
                                        <Trans>Manage presets</Trans>
                                    </Link>
                                </PopoverFooter>
                            </Command>
                        </PopoverContent>
                    </Popover>
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

export default PresetPicker
