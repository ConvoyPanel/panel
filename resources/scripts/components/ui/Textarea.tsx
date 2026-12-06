import { cn } from '@/utils'
import * as React from 'react'

import {
    fieldDisabled,
    fieldFocus,
    fieldInvalid,
    fieldSurface,
    fieldText,
    fieldTransition,
} from '@/components/ui/Field/field-styles.ts'

export interface TextareaProps extends React.ComponentProps<'textarea'> {}

/** The 36px field, grown to its content: same surface, 8px above the text. */
const Textarea = React.forwardRef<HTMLTextAreaElement, TextareaProps>(
    ({ className, ...props }, ref) => (
        <textarea
            data-slot='textarea'
            className={cn(
                fieldSurface,
                fieldFocus,
                fieldInvalid,
                fieldDisabled,
                fieldTransition,
                fieldText,
                'flex field-sizing-content min-h-16 w-full px-3 py-2',
                className
            )}
            ref={ref}
            {...props}
        />
    )
)
Textarea.displayName = 'Textarea'

export { Textarea }
