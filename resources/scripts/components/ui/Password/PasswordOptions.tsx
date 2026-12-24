import { Trans, useLingui } from '@lingui/react/macro'
import { IconAdjustmentsHorizontal, IconRefresh } from '@tabler/icons-react'
import { type ReactNode, type RefObject, useId } from 'react'

import { Button } from '@/components/ui/Button'
import { useHoldDialogDismiss } from '@/components/ui/Dialog/dismissal.ts'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'
import { Slider } from '@/components/ui/Slider'
import { Switch } from '@/components/ui/Switch'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

import {
    type PasswordRecipe,
    type PasswordUse,
    lengths,
    separators,
    wordCounts,
} from './password-generator.ts'

const Row = ({
    label,
    hint,
    htmlFor,
    children,
}: {
    label: string
    hint?: string
    htmlFor?: string
    children: ReactNode
}) => (
    <div
        className={
            'flex min-h-6 items-center justify-between gap-3 pointer-coarse:min-h-8'
        }
    >
        <label htmlFor={htmlFor} className={'text-foreground'}>
            {label}
            {hint && (
                <span className={'text-muted-foreground ml-1.5 text-[13px]'}>
                    {hint}
                </span>
            )}
        </label>
        {children}
    </div>
)

const Toggle = ({
    label,
    hint,
    checked,
    required = false,
    onChange,
}: {
    label: string
    hint?: string
    checked: boolean
    /** Stays on: the password isn't accepted without it. */
    required?: boolean
    onChange: (checked: boolean) => void
}) => {
    const id = useId()

    return (
        <Row label={label} hint={hint} htmlFor={id}>
            <Switch
                id={id}
                checked={checked}
                disabled={required}
                onCheckedChange={onChange}
            />
        </Row>
    )
}

const Amount = ({
    label,
    value,
    onChange,
    ...range
}: {
    label: string
    value: number
    onChange: (value: number) => void
    min: number
    max: number
}) => (
    <div className={'flex flex-col'}>
        <Row label={label}>
            <span className={'text-foreground font-medium tabular-nums'}>
                {value}
            </span>
        </Row>
        <Slider
            aria-label={label}
            value={value}
            onValueChange={onChange}
            {...range}
        />
    </div>
)

interface Props {
    open: boolean
    onOpenChange: (open: boolean) => void
    /** The field, which the menu opens beside so that the password stays in view. */
    anchor: RefObject<HTMLElement | null>
    recipe: PasswordRecipe
    use: PasswordUse
    onChange: (recipe: PasswordRecipe) => void
    /** Another password from the same settings. */
    onRepeat: () => void
}

/** What Generate makes: random characters or a passphrase. */
const PasswordOptions = ({
    open,
    onOpenChange,
    anchor,
    recipe,
    use,
    onChange,
    onRepeat,
}: Props) => {
    const { t } = useLingui()
    const set = (next: Partial<PasswordRecipe>) =>
        onChange({ ...recipe, ...next })

    useHoldDialogDismiss(open)

    return (
        <Popover open={open} onOpenChange={onOpenChange}>
            <PopoverTrigger
                render={
                    <Button
                        type={'button'}
                        variant={'ghost'}
                        size={'icon-sm'}
                        className={'text-muted-foreground -my-1 size-6'}
                        aria-label={t`Password options`}
                    >
                        <IconAdjustmentsHorizontal className={'size-[15px]'} />
                    </Button>
                }
            />
            <PopoverContent
                anchor={anchor}
                align={'end'}
                sideOffset={6}
                className={'w-72 overflow-y-auto *:shrink-0'}
            >
                <div className={'flex items-center gap-1.5'}>
                    <SegmentedControl
                        aria-label={t`Kind of password`}
                        value={recipe.kind}
                        onValueChange={kind => set({ kind })}
                        className={'flex flex-1'}
                    >
                        <SegmentedControlItem
                            value={'random'}
                            className={'flex-1'}
                        >
                            <Trans>Random</Trans>
                        </SegmentedControlItem>
                        <SegmentedControlItem
                            value={'passphrase'}
                            className={'flex-1'}
                        >
                            <Trans>Passphrase</Trans>
                        </SegmentedControlItem>
                    </SegmentedControl>
                    <Button
                        type={'button'}
                        variant={'ghost'}
                        size={'icon-sm'}
                        className={'-mr-1.5'}
                        aria-label={t`Generate another`}
                        onClick={onRepeat}
                    >
                        <IconRefresh />
                    </Button>
                </div>
                {recipe.kind === 'random' ? (
                    <>
                        <Amount
                            label={t`Length`}
                            value={recipe.length}
                            onChange={length => set({ length })}
                            {...lengths}
                        />
                        <Toggle
                            label={t`Symbols`}
                            hint={'! # % ='}
                            checked={recipe.symbols}
                            required={use === 'server'}
                            onChange={symbols => set({ symbols })}
                        />
                        <Toggle
                            label={t`No look-alikes`}
                            hint={'0 O 1 l I'}
                            checked={recipe.distinct}
                            onChange={distinct => set({ distinct })}
                        />
                    </>
                ) : (
                    <>
                        <Amount
                            label={t`Words`}
                            value={recipe.words}
                            onChange={count => set({ words: count })}
                            {...wordCounts}
                        />
                        <Row label={t`Separator`}>
                            <SegmentedControl
                                size={'sm'}
                                aria-label={t`Separator`}
                                value={recipe.separator}
                                onValueChange={separator => set({ separator })}
                            >
                                {separators.map(separator => (
                                    <SegmentedControlItem
                                        key={separator}
                                        value={separator}
                                        className={'w-9 px-0'}
                                    >
                                        {separator}
                                    </SegmentedControlItem>
                                ))}
                            </SegmentedControl>
                        </Row>
                        <Toggle
                            label={t`Capitals`}
                            checked={recipe.capitals}
                            required={use === 'server'}
                            onChange={capitals => set({ capitals })}
                        />
                        <Toggle
                            label={t`Number`}
                            checked={recipe.number}
                            required={use === 'server'}
                            onChange={number => set({ number })}
                        />
                    </>
                )}
            </PopoverContent>
        </Popover>
    )
}

export default PasswordOptions
