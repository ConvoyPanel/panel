import { cn } from '@/utils'
import type { MessageDescriptor } from '@lingui/core'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCheck } from '@tabler/icons-react'

type State = 'current' | 'done' | 'upcoming'

/**
 * A step's marker, always filled (NewServerSteps board): the current step is
 * an ink circle with its number in white, a done one a soft gray circle with
 * a check, an upcoming one gray with a faint number.
 */
const Marker = ({ state, number }: { state: State; number: number }) => (
    <span
        aria-hidden
        className={cn(
            'grid size-5 shrink-0 place-items-center rounded-full text-xs leading-none font-medium tabular-nums',
            state === 'current' && 'bg-primary text-primary-foreground',
            state === 'done' && 'bg-segment text-foreground',
            state === 'upcoming' && 'bg-hover text-faint'
        )}
    >
        {state === 'done' ? (
            <IconCheck className={'size-[11px]'} stroke={3} />
        ) : (
            number
        )}
    </span>
)

interface Props {
    steps: { id: string; label: MessageDescriptor }[]
    /** What was chosen on each step, by step id, shown under its label. */
    summary: Record<string, string | null | undefined>
    current: number
    /** Steps that passed their Continue. */
    done: Set<number>
    onSelect: (index: number) => void
}

/**
 * A stepped page's steps (New server, Import server), each with what was
 * chosen under its label. A
 * step can be revisited; going forward past the current one validates it
 * first (the page decides).
 */
const StepList = ({ steps, summary, current, done, onSelect }: Props) => {
    const { t, i18n } = useLingui()
    const active = steps[current]?.label
    const position = current + 1
    const total = steps.length
    const stateOf = (index: number): State =>
        index === current ? 'current' : done.has(index) ? 'done' : 'upcoming'

    return (
        <>
            <nav
                aria-label={t`Steps`}
                className={'hidden flex-col gap-0.5 @3xl:flex'}
            >
                {steps.map((step, index) => {
                    const state = stateOf(index)
                    const value = summary[step.id]

                    return (
                        <button
                            key={step.id}
                            type={'button'}
                            aria-current={
                                state === 'current' ? 'step' : undefined
                            }
                            onClick={() => onSelect(index)}
                            className={cn(
                                'rounded-control focus-visible:shadow-focus flex w-full cursor-default items-start gap-2.5 px-2.5 py-2 text-left outline-none',
                                'transition-colors duration-150 motion-reduce:transition-none',
                                state === 'current'
                                    ? 'bg-hover'
                                    : 'hover:bg-hover/60'
                            )}
                        >
                            <Marker state={state} number={index + 1} />
                            <span className={'flex min-w-0 flex-col'}>
                                <span
                                    className={cn(
                                        state === 'upcoming'
                                            ? 'text-muted-foreground'
                                            : 'text-foreground font-medium'
                                    )}
                                >
                                    {i18n._(step.label)}
                                </span>
                                {value && (
                                    <span
                                        className={
                                            'text-hint text-muted-foreground truncate tabular-nums'
                                        }
                                    >
                                        {value}
                                    </span>
                                )}
                            </span>
                        </button>
                    )
                })}
            </nav>
            {/* Narrow: the current step only, with where it sits. */}
            <div className={'flex items-center gap-2.5 @3xl:hidden'}>
                <Marker state={'current'} number={position} />
                <span className={'text-foreground font-medium'}>
                    {active && i18n._(active)}
                </span>
                <span className={'text-hint text-faint tabular-nums'}>
                    <Trans>
                        {position} of {total}
                    </Trans>
                </span>
            </div>
        </>
    )
}

export default StepList
