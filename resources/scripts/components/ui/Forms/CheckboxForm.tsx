import { cn } from '@/utils'
import { HTMLAttributes, ReactNode } from 'react'

import { Checkbox, CheckboxProps } from '@/components/ui/Checkbox'
import { choiceCard } from '@/components/ui/Field/field-styles.ts'
import {
    FormControl,
    FormDescription,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'

interface Props extends CheckboxProps {
    name: string
    label?: string
    description?: ReactNode
    showErrors?: boolean
    formItemProps?: HTMLAttributes<HTMLDivElement>
}

/**
 * A yes-or-no question inside a form or a wizard, as a boxed card: checkbox,
 * then the label at 14px medium and an optional hint (Components board,
 * "Choices in a form"). The card firms up once checked. In a settings card use
 * `SwitchRow` instead.
 */
const CheckboxForm = ({
    name,
    label,
    description,
    showErrors,
    formItemProps,
    disabled,
    ...props
}: Props) => {
    return (
        <FormField
            name={name}
            render={({ field, formState }) => (
                <FormItem
                    {...formItemProps}
                    className={cn(
                        choiceCard,
                        'flex-row items-start gap-2.5 px-3 py-[11px]',
                        formItemProps?.className
                    )}
                >
                    <FormControl>
                        <Checkbox
                            {...props}
                            className={cn('mt-0.5', props.className)}
                            // Never pass `undefined`: Base UI latches
                            // controlled-ness on the first render, so a field
                            // whose form has no `defaultValues` would stay
                            // uncontrolled and ignore every later value.
                            checked={field.value ?? false}
                            onCheckedChange={field.onChange}
                            disabled={disabled}
                            // Not disabled while saving: see InputForm.
                            readOnly={props.readOnly || formState.isSubmitting}
                        />
                    </FormControl>
                    <div className='flex min-w-0 flex-col gap-0.5'>
                        {label && (
                            <FormLabel className={'text-sm'}>{label}</FormLabel>
                        )}
                        {description && (
                            <FormDescription>{description}</FormDescription>
                        )}
                        {showErrors && <FormMessage />}
                    </div>
                </FormItem>
            )}
        />
    )
}

export default CheckboxForm
