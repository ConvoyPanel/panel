import { cn } from '@/utils'
import * as LabelPrimitive from '@radix-ui/react-label'
import { ComponentPropsWithoutRef, ElementRef, forwardRef } from 'react'

import { Label } from '@/components/ui/Label'

import useFormField from './use-form-field'

const FormLabel = forwardRef<
    ElementRef<typeof LabelPrimitive.Root>,
    ComponentPropsWithoutRef<typeof LabelPrimitive.Root>
>(({ className, ...props }, ref) => {
    const { formItemId } = useFormField()

    // The label stays ink when the field is invalid: the red ring and the
    // message under the field carry the error (Components board, "Memory").
    return (
        <Label
            ref={ref}
            data-slot='field-label'
            className={cn(
                'group/field-label peer/field-label flex w-fit gap-2',
                className
            )}
            htmlFor={formItemId}
            {...props}
        />
    )
})
FormLabel.displayName = 'FormLabel'

export default FormLabel
