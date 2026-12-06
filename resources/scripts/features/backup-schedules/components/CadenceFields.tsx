import { Toggle as TogglePrimitive } from '@base-ui/react/toggle'
import { ToggleGroup as ToggleGroupPrimitive } from '@base-ui/react/toggle-group'
import { useFormContext, useWatch } from 'react-hook-form'

import {
    Collapsible,
    CollapsiblePanel,
    CollapsibleTrigger,
} from '@/components/ui/Collapsible'
import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import { InputForm, SelectForm } from '@/components/ui/Forms'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

import { type BackupFrequency, WEEKDAYS, ordinal } from '../cadence.ts'

const DAYS_OF_MONTH = Array.from({ length: 28 }, (_, i) => ({
    value: String(i + 1),
    label: ordinal(i + 1),
}))

/**
 * Repeats, its days, a UTC time and how many to keep (New schedule board).
 * Lives inside a react-hook-form `Form` whose values extend CadenceFormValues.
 */
export const CadenceFields = () => {
    const { control } = useFormContext()
    const frequency = useWatch({
        control,
        name: 'frequency',
    }) as BackupFrequency

    const time = (
        <InputForm
            name={'time'}
            label={'Time'}
            suffix={'UTC'}
            inputMode={'numeric'}
            autoComplete={'off'}
            placeholder={'03:00'}
            className={'tabular-nums'}
        />
    )
    const keep = (
        <InputForm
            name={'keep'}
            label={'Keep'}
            suffix={'backups'}
            inputMode={'numeric'}
            autoComplete={'off'}
            className={'tabular-nums'}
        />
    )

    return (
        <>
            <FormField
                name={'frequency'}
                render={({ field }) => (
                    <FormItem>
                        <FormLabel>Repeats</FormLabel>
                        <FormControl>
                            <SegmentedControl
                                size={'lg'}
                                value={field.value}
                                onValueChange={field.onChange}
                                aria-label={'Repeats'}
                                className={'flex w-full'}
                            >
                                <SegmentedControlItem
                                    value={'daily'}
                                    className={'flex-1'}
                                >
                                    Daily
                                </SegmentedControlItem>
                                <SegmentedControlItem
                                    value={'weekly'}
                                    className={'flex-1'}
                                >
                                    Weekly
                                </SegmentedControlItem>
                                <SegmentedControlItem
                                    value={'monthly'}
                                    className={'flex-1'}
                                >
                                    Monthly
                                </SegmentedControlItem>
                            </SegmentedControl>
                        </FormControl>
                    </FormItem>
                )}
            />

            {frequency === 'weekly' && (
                <FormField
                    name={'weekdays'}
                    render={({ field }) => (
                        <FormItem className={'-mt-2'}>
                            <FormControl>
                                <ToggleGroupPrimitive
                                    multiple
                                    aria-label={'Days'}
                                    value={(field.value as number[]).map(
                                        String
                                    )}
                                    onValueChange={value =>
                                        field.onChange(value.map(Number))
                                    }
                                    className={'grid grid-cols-7 gap-1.5'}
                                >
                                    {WEEKDAYS.map(day => (
                                        <TogglePrimitive
                                            key={day.value}
                                            value={String(day.value)}
                                            aria-label={day.plural}
                                            className={
                                                'rounded-control bg-card text-hint text-muted-foreground shadow-card hover:bg-hover focus-visible:shadow-focus aria-pressed:bg-primary aria-pressed:text-primary-foreground h-8 font-medium transition-[color,background-color,box-shadow] duration-150 ease-out outline-none select-none aria-pressed:shadow-[inset_0_1px_0_rgba(255,255,255,0.16),0_1px_2px_rgba(0,0,0,0.3)] motion-reduce:transition-none'
                                            }
                                        >
                                            {day.short}
                                        </TogglePrimitive>
                                    ))}
                                </ToggleGroupPrimitive>
                            </FormControl>
                            <FormMessage />
                        </FormItem>
                    )}
                />
            )}

            {frequency === 'monthly' ? (
                <div className={'grid grid-cols-3 items-start gap-4'}>
                    <SelectForm
                        name={'dayOfMonth'}
                        label={'Day'}
                        items={DAYS_OF_MONTH}
                    />
                    {time}
                    {keep}
                </div>
            ) : (
                <div className={'grid grid-cols-2 items-start gap-4'}>
                    {time}
                    {keep}
                </div>
            )}
        </>
    )
}

// Mode decides what happens to a running server, so the hint says so.
const modeItems = [
    { value: 'snapshot', label: 'Snapshot' },
    { value: 'suspend', label: 'Suspend' },
    { value: 'kill', label: 'Stop' },
]

const modeHints: Record<string, string> = {
    snapshot: 'The server keeps running',
    suspend: 'The server pauses while it runs',
    kill: 'The server stops while it runs',
}

const compressionItems = [
    { value: 'zstd', label: 'ZSTD' },
    { value: 'gzip', label: 'GZIP' },
    { value: 'lzo', label: 'LZO' },
    { value: 'none', label: 'None' },
]

/** Mode and compression, folded away: the defaults suit almost everyone. */
export const AdvancedFields = () => {
    const mode = useWatch({ name: 'mode' }) as string

    return (
        <Collapsible>
            <CollapsibleTrigger>Advanced</CollapsibleTrigger>
            <CollapsiblePanel>
                <div className={'grid grid-cols-2 items-start gap-4 pt-3'}>
                    <SelectForm
                        name={'mode'}
                        label={'Mode'}
                        items={modeItems}
                        description={modeHints[mode]}
                    />
                    <SelectForm
                        name={'compressionType'}
                        label={'Compression'}
                        items={compressionItems}
                    />
                </div>
            </CollapsiblePanel>
        </Collapsible>
    )
}
