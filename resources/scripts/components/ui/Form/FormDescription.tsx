import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

import useFormField from './use-form-field.ts'

const FormDescription = forwardRef<
    HTMLParagraphElement,
    HTMLAttributes<HTMLParagraphElement>
>(({ className, ...props }, ref) => {
    const { formDescriptionId } = useFormField()

    return (
        <p
            ref={ref}
            id={formDescriptionId}
            data-slot='field-description'
            className={cn(
                'text-hint text-muted-foreground font-normal',
                className
            )}
            {...props}
        />
    )
})
FormDescription.displayName = 'FormDescription'

export default FormDescription
