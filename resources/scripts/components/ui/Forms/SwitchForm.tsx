import { cn } from '@/utils'
import { HTMLAttributes, ReactNode } from 'react'

import {
    FormControl,
    FormDescription,
    FormField,
    FormItem,
    FormLabel,
} from '@/components/ui/Form'
import { Switch, SwitchProps } from '@/components/ui/Switch'

export interface SwitchFormProps extends SwitchProps {
    name: string
    label?: string
    description?: ReactNode
    formItemProps?: HTMLAttributes<HTMLDivElement>
}

/**
 * A switch with its label and optional hint on the left and the switch on the
 * right, with no chrome of its own. In a settings card reach for `SwitchRow`,
 * which is this with the row's padding and the hairline between rows.
 */
const SwitchForm = ({
    name,
    label,
    description,
    formItemProps,
    disabled,
    ...props
}: SwitchFormProps) => {
    return (
        <FormField
            name={name}
            render={({ field, formState }) => (
                <FormItem
                    {...formItemProps}
                    className={cn(
                        'flex-row items-center justify-between gap-6',
                        formItemProps?.className
                    )}
                >
                    <div className={'flex min-w-0 flex-col gap-0.5'}>
                        {label && (
                            <FormLabel className={'text-sm'}>{label}</FormLabel>
                        )}
                        {description && (
                            <FormDescription>{description}</FormDescription>
                        )}
                    </div>
                    <FormControl>
                        <Switch
                            {...props}
                            // See CheckboxForm: `undefined` here latches the
                            // switch uncontrolled for its whole lifetime.
                            checked={field.value ?? false}
                            onCheckedChange={field.onChange}
                            disabled={disabled}
                            // Not disabled while saving: see InputForm.
                            readOnly={props.readOnly || formState.isSubmitting}
                        />
                    </FormControl>
                </FormItem>
            )}
        />
    )
}

export default SwitchForm
