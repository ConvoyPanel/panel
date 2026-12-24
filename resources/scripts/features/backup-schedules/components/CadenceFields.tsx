import { Toggle as TogglePrimitive } from '@base-ui/react/toggle'
import { ToggleGroup as ToggleGroupPrimitive } from '@base-ui/react/toggle-group'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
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

import {
    type BackupFrequency,
    WEEKDAYS,
    ordinal,
    shortWeekday,
    toLocalTime,
} from '../cadence.ts'

const daysOfMonth = () =>
    Array.from({ length: 28 }, (_, i) => ({
        value: String(i + 1),
        label: ordinal(i + 1),
    }))

/**
 * Repeats, its days, a UTC time and how many to keep (New schedule board).
 * Lives inside a react-hook-form `Form` whose values extend CadenceFormValues.
 */
export const CadenceFields = () => {
    const { t, i18n } = useLingui()
    const { control } = useFormContext()
    const frequency = useWatch({
        control,
        name: 'frequency',
    }) as BackupFrequency

    const local = toLocalTime(String(useWatch({ control, name: 'time' }) ?? ''))

    const localTime = () => {
        if (!local) return undefined

        const { time, dayShift } = local
        // Which day it is only matters where the schedule names one.
        if (frequency !== 'daily' && dayShift === 1) {
            return t`${time} your time, the next day`
        }
        if (frequency !== 'daily' && dayShift === -1) {
            return t`${time} your time, the day before`
        }

        return t`${time} your time`
    }

    const time = (
        <InputForm
            name={'time'}
            label={t`Time`}
            suffix={'UTC'}
            inputMode={'numeric'}
            autoComplete={'off'}
            placeholder={'03:00'}
            description={localTime()}
            className={'tabular-nums'}
        />
    )
    const keep = (
        <InputForm
            name={'keep'}
            label={t`Keep`}
            suffix={t`backups`}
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
                        <FormLabel>
                            <Trans>Repeats</Trans>
                        </FormLabel>
                        <FormControl>
                            <SegmentedControl
                                size={'lg'}
                                value={field.value}
                                onValueChange={field.onChange}
                                aria-label={t`Repeats`}
                                className={'flex w-full'}
                            >
                                <SegmentedControlItem
                                    value={'daily'}
                                    className={'flex-1'}
                                >
                                    <Trans>Daily</Trans>
                                </SegmentedControlItem>
                                <SegmentedControlItem
                                    value={'weekly'}
                                    className={'flex-1'}
                                >
                                    <Trans>Weekly</Trans>
                                </SegmentedControlItem>
                                <SegmentedControlItem
                                    value={'monthly'}
                                    className={'flex-1'}
                                >
                                    <Trans>Monthly</Trans>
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
                                    aria-label={t`Days`}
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
                                            aria-label={i18n._(day.plural)}
                                            className={
                                                'rounded-control bg-card text-hint text-muted-foreground shadow-card hover:bg-hover focus-visible:shadow-focus aria-pressed:bg-primary aria-pressed:text-primary-foreground h-8 font-medium transition-[color,background-color,box-shadow] duration-150 ease-out outline-none select-none aria-pressed:shadow-[inset_0_1px_0_rgba(255,255,255,0.16),0_1px_2px_rgba(0,0,0,0.3)] motion-reduce:transition-none'
                                            }
                                        >
                                            {shortWeekday(day.value)}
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
                        label={t`Day`}
                        items={daysOfMonth()}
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
    { value: 'snapshot', label: msg`Snapshot` },
    {
        value: 'suspend',
        label: msg({ message: 'Suspend', context: 'backup mode' }),
    },
    { value: 'kill', label: msg`Stop` },
]

const modeHints: Record<string, MessageDescriptor> = {
    snapshot: msg`The server keeps running`,
    suspend: msg`The server pauses while it runs`,
    kill: msg`The server stops while it runs`,
}

const compressionItems = [
    { value: 'zstd', label: 'ZSTD' },
    { value: 'gzip', label: 'GZIP' },
    { value: 'lzo', label: 'LZO' },
]

/** Mode and compression, folded away: the defaults suit almost everyone. */
export const AdvancedFields = ({
    canCompress = true,
}: {
    /** False when the backups go to a Proxmox Backup Server. */
    canCompress?: boolean
}) => {
    const { t, i18n } = useLingui()
    const mode = useWatch({ name: 'mode' }) as string

    return (
        <Collapsible>
            <CollapsibleTrigger>
                <Trans>Advanced</Trans>
            </CollapsibleTrigger>
            <CollapsiblePanel>
                <div className={'grid grid-cols-2 items-start gap-4 pt-3'}>
                    <SelectForm
                        name={'mode'}
                        label={t`Mode`}
                        items={modeItems.map(item => ({
                            ...item,
                            label: i18n._(item.label),
                        }))}
                        description={modeHints[mode] && i18n._(modeHints[mode])}
                    />
                    {canCompress && (
                        <SelectForm
                            name={'compressionType'}
                            label={t`Compression`}
                            items={[
                                ...compressionItems,
                                { value: 'none', label: t`None` },
                            ]}
                        />
                    )}
                </div>
            </CollapsiblePanel>
        </Collapsible>
    )
}
