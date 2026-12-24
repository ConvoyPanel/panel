import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

import { useShownField } from './shown-fields'
import useFormField from './use-form-field'

const FormMessage = forwardRef<
    HTMLParagraphElement,
    HTMLAttributes<HTMLParagraphElement>
>(({ className, children, ...props }, ref) => {
    const { name, error, formMessageId } = useFormField()
    // An error on an entry of the field (`events.2`) has no message here, and
    // FormErrors shows it.
    const body = error?.message ? String(error.message) : children

    useShownField(name)

    if (!body) {
        return null
    }

    return (
        <p
            ref={ref}
            id={formMessageId}
            role='alert'
            data-slot='field-error'
            className={cn('text-hint text-danger-text font-normal', className)}
            {...props}
        >
            {body}
        </p>
    )
})
FormMessage.displayName = 'FormMessage'

export default FormMessage
