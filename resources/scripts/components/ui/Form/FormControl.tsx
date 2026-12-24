import { Slot } from '@radix-ui/react-slot'
import {
    ComponentPropsWithoutRef,
    ElementRef,
    cloneElement,
    forwardRef,
    isValidElement,
} from 'react'

import { useFormAccess } from './form-access.ts'
import useFormField from './use-form-field'

const FormControl = forwardRef<
    ElementRef<typeof Slot>,
    ComponentPropsWithoutRef<typeof Slot>
>(({ children, ...props }, ref) => {
    const { error, formItemId, formDescriptionId, formMessageId } =
        useFormField()
    const canEdit = useFormAccess()

    return (
        <Slot
            ref={ref}
            id={formItemId}
            aria-describedby={
                !error
                    ? `${formDescriptionId}`
                    : `${formDescriptionId} ${formMessageId}`
            }
            aria-invalid={!!error}
            {...props}
        >
            {/* On the field itself: its own props win over the slot's. */}
            {canEdit || !isValidElement<{ disabled?: boolean }>(children)
                ? children
                : cloneElement(children, { disabled: true })}
        </Slot>
    )
})
FormControl.displayName = 'FormControl'

export default FormControl
