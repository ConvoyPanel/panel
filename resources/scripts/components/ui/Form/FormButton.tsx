import { forwardRef } from 'react'
import { useFormContext } from 'react-hook-form'

import { Button, ButtonProps } from '@/components/ui/Button'

/**
 * The form's submit button, busy while the form saves. It is the only part of
 * the form that shows the save: the `Forms` fields go read-only rather than
 * disabled, so a fast save doesn't flash every field grey.
 */
const FormButton = forwardRef<
    HTMLButtonElement,
    Omit<ButtonProps, 'type' | 'loading'>
>((props, ref) => {
    const { formState } = useFormContext()

    return (
        <Button
            type={'submit'}
            loading={formState.isSubmitting}
            {...props}
            ref={ref}
        />
    )
})
FormButton.displayName = 'FormButton'

export default FormButton
