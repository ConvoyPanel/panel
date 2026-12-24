import { Trans, useLingui } from '@lingui/react/macro'
import { IconChevronDown } from '@tabler/icons-react'
import { formatDate, parseISO } from 'date-fns'
import { useId } from 'react'

import { Button } from '@/components/ui/Button'
import { Input } from '@/components/ui/Input'
import { Label } from '@/components/ui/Label'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'

/** Days as `YYYY-MM-DD` in the reader's time zone, or null for no limit. */
export interface DateRange {
    since: string | null
    until: string | null
}

interface Props extends DateRange {
    onChange: (range: DateRange) => void
}

const day = (date: string) => formatDate(parseISO(date), 'PP')

/** Narrows a list to the days from one date to another, both included. */
const DateRangeFilter = ({ since, until, onChange }: Props) => {
    const { t } = useLingui()
    const id = useId()

    const label = () => {
        const from = since && day(since)
        const to = until && day(until)

        if (from && to) return from === to ? from : `${from} – ${to}`
        if (from) return t`From ${from}`
        if (to) return t`Until ${to}`

        return t`Dates`
    }

    return (
        <Popover>
            <PopoverTrigger asChild>
                <Button variant='outline' className='pr-2.5 tabular-nums'>
                    {label()}
                    <IconChevronDown className='text-faint size-3.5' />
                </Button>
            </PopoverTrigger>
            <PopoverContent
                className='flex w-60 flex-col gap-3 p-3'
                align='start'
            >
                <div className='flex flex-col gap-1.5'>
                    <Label htmlFor={`${id}-since`}>
                        <Trans>From</Trans>
                    </Label>
                    <Input
                        id={`${id}-since`}
                        type='date'
                        value={since ?? ''}
                        max={until ?? undefined}
                        onChange={event =>
                            onChange({
                                since: event.target.value || null,
                                until,
                            })
                        }
                    />
                </div>
                <div className='flex flex-col gap-1.5'>
                    <Label htmlFor={`${id}-until`}>
                        <Trans>To</Trans>
                    </Label>
                    <Input
                        id={`${id}-until`}
                        type='date'
                        value={until ?? ''}
                        min={since ?? undefined}
                        onChange={event =>
                            onChange({
                                since,
                                until: event.target.value || null,
                            })
                        }
                    />
                </div>
                {(since || until) && (
                    <Button
                        variant='ghost'
                        size='sm'
                        onClick={() => onChange({ since: null, until: null })}
                    >
                        <Trans>Clear dates</Trans>
                    </Button>
                )}
            </PopoverContent>
        </Popover>
    )
}

export default DateRangeFilter
