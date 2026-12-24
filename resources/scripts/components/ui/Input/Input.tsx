import { cn } from '@/utils'
import { InputHTMLAttributes, forwardRef } from 'react'

import {
    fieldDisabled,
    fieldFocus,
    fieldInvalid,
    fieldSurface,
    fieldText,
    fieldTransition,
} from '@/components/ui/Field/field-styles.ts'

export interface InputProps extends InputHTMLAttributes<HTMLInputElement> {}

/**
 * A 36px text field: white with the ring, 12px of padding, the focus ring on
 * focus (Components board, "Fields"). The shared surface lives in
 * `Field/field-styles.ts` so InputGroup, Textarea and the Select trigger match
 * it exactly. Keep the fill in the primitive: forms also sit on the gray panel,
 * where a transparent field would read as disabled (docs/card-design.md).
 */
const Input = forwardRef<HTMLInputElement, InputProps>(
    ({ className, type, ...props }, ref) => (
        <input
            type={type}
            // The number pad: without it iOS opens the punctuation keyboard.
            inputMode={type === 'number' ? 'numeric' : undefined}
            data-slot={'input'}
            className={cn(
                fieldSurface,
                fieldFocus,
                fieldInvalid,
                fieldDisabled,
                fieldTransition,
                fieldText,
                'h-9 w-full min-w-0 px-3',
                // A file field lays its button and file name out from the
                // top, not the middle: 6px above and below the 24px button
                // centers them in the 36px field.
                type === 'file' && 'py-1.5',
                'file:text-foreground file:inline-flex file:h-6 file:border-0 file:bg-transparent file:text-sm file:font-medium',
                className
            )}
            ref={ref}
            {...props}
        />
    )
)
Input.displayName = 'Input'

export default Input
