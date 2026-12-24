import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import { ReactNode, useEffect, useRef } from 'react'
import { ControllerRenderProps } from 'react-hook-form'

import { settingRow } from '@/components/ui/Field/field-styles.ts'
import {
    FormControl,
    FormDescription,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
    useFormAccess,
} from '@/components/ui/Form'
import { InputProps } from '@/components/ui/Input'
import {
    InputGroup,
    InputGroupAddon,
    InputGroupInput,
    InputGroupText,
} from '@/components/ui/InputGroup'
import { Switch } from '@/components/ui/Switch'

type OffValue = number | string | null

interface Props extends Omit<
    InputProps,
    'name' | 'value' | 'defaultValue' | 'onChange' | 'className'
> {
    name: string
    label: string
    description?: ReactNode
    /** Unit inside the field's trailing edge while the limit applies. */
    suffix?: ReactNode
    /** What the off field reads: `Unlimited`, `Unmetered` or `Uncapped`. */
    offLabel?: string
    /**
     * What the form holds while the limit is off. The schemas and submit
     * handlers already speak `-1`, so that is the default; the person filling
     * in the form never sees or types it.
     */
    offValue?: OffValue
    /** Row chrome; pass `px-0` when the row sits in already padded content. */
    className?: string
    /** The number field's width; 132px by default (Components board). */
    fieldClassName?: string
}

const isOffValue = (value: unknown, offValue: OffValue) =>
    offValue === null
        ? value === null
        : value !== '' && value != null && Number(value) === Number(offValue)

type RowProps = Omit<Props, 'name'> & {
    field: ControllerRenderProps
    isSubmitting: boolean
}

const LimitFieldRow = ({
    field,
    isSubmitting,
    label,
    description,
    suffix,
    offLabel,
    offValue = -1,
    className,
    fieldClassName,
    disabled: isOff = false,
    type = 'number',
    ...props
}: RowProps) => {
    const { t } = useLingui()
    const canEdit = useFormAccess()
    const disabled = isOff || !canEdit
    const off = isOffValue(field.value, offValue)
    const inputRef = useRef<HTMLInputElement | null>(null)
    // The last value the limit had, so off and on again restores it.
    const lastOn = useRef<unknown>(undefined)
    const focusOnNextRender = useRef(false)

    // Turning the limit on hands the cursor to the number it now needs.
    useEffect(() => {
        if (!off && focusOnNextRender.current) {
            focusOnNextRender.current = false
            inputRef.current?.focus()
            inputRef.current?.select()
        }
    })

    const setOn = (on: boolean) => {
        if (on) {
            focusOnNextRender.current = true
            field.onChange(lastOn.current ?? '')

            return
        }

        lastOn.current = field.value
        // Keep the type the form already holds, so a form seeded with '-1'
        // is not marked dirty by switching off and on again.
        field.onChange(
            typeof field.value === 'string' && offValue !== null
                ? String(offValue)
                : offValue
        )
    }

    return (
        <FormItem
            data-slot={'setting-row'}
            className={cn(
                settingRow,
                // Wraps where the label has no room beside the field, as on
                // a 320px phone.
                'flex-row flex-wrap gap-y-1.5 py-2 pr-3',
                className
            )}
        >
            <div className={'flex min-w-min flex-1 flex-col gap-0.5'}>
                <FormLabel className={'text-sm'}>{label}</FormLabel>
                {description && (
                    <FormDescription>{description}</FormDescription>
                )}
                <FormMessage />
            </div>
            <div className={'ml-auto flex shrink-0 items-center gap-3'}>
                {/* Not disabled while saving: see InputForm. */}
                <Switch
                    aria-label={label}
                    checked={!off}
                    onCheckedChange={setOn}
                    disabled={disabled}
                    readOnly={isSubmitting}
                />
                <InputGroup className={cn('w-[132px]', fieldClassName)}>
                    <FormControl>
                        <InputGroupInput
                            {...props}
                            // No spinner: in a 132px field it costs the
                            // digits their room. Arrow keys still step.
                            className={
                                '[appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none'
                            }
                            ref={element => {
                                field.ref(element)
                                inputRef.current = element
                            }}
                            name={field.name}
                            onBlur={field.onBlur}
                            {...(off
                                ? {
                                      type: 'text',
                                      value: offLabel ?? t`Unlimited`,
                                      readOnly: true,
                                      disabled: true,
                                  }
                                : {
                                      type,
                                      value: field.value ?? '',
                                      onChange: field.onChange,
                                      disabled,
                                      readOnly: isSubmitting,
                                  })}
                        />
                    </FormControl>
                    {suffix && !off && (
                        <InputGroupAddon align={'inline-end'}>
                            <InputGroupText>{suffix}</InputGroupText>
                        </InputGroupAddon>
                    )}
                </InputGroup>
            </div>
        </FormItem>
    )
}

/**
 * A limit that may or may not apply: label, then a switch, then the number
 * with its unit (Components board, "Limits"). Switch on means the limit
 * applies and the field takes the number, focused and selected. Off shows a
 * disabled field reading `Unlimited` (or `Unmetered`, `Uncapped`) and writes
 * `offValue` (-1 by default) into the form, so existing schemas and submit
 * handlers are untouched and nobody types a sentinel.
 *
 * It is a row: put several straight into a `flush` card and the hairlines
 * between them reach its edges.
 *
 *     <CardContent variant={'flush'}>
 *         <LimitField name={'bandwidth'} label={'Bandwidth'} suffix={'MiB'}
 *             offLabel={'Unmetered'} min={0} />
 *         <LimitField name={'speedLimit'} label={'Speed limit'} suffix={'MB/s'}
 *             offLabel={'Uncapped'} step={'any'} min={1} />
 *     </CardContent>
 */
const LimitField = ({ name, ...props }: Props) => (
    <FormField
        name={name}
        render={({ field, formState }) => (
            <LimitFieldRow
                {...props}
                field={field}
                isSubmitting={formState.isSubmitting}
            />
        )}
    />
)

export default LimitField
