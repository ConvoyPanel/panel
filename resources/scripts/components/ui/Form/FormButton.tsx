import { forwardRef } from 'react'
import { useFormContext } from 'react-hook-form'

import { Button, ButtonProps } from '@/components/ui/Button'

import { useFormAccess } from './form-access.ts'

/**
 * The form's submit button, busy while the form saves. It is the only part of
 * the form that shows the save: the `Forms` fields go read-only rather than
 * disabled, so a fast save doesn't flash every field gray. A role that can't
 * save the form gets no button.
 */
const FormButton = forwardRef<
    HTMLButtonElement,
    Omit<ButtonProps, 'type' | 'loading'>
>((props, ref) => {
    const { formState } = useFormContext()

    if (!useFormAccess()) return null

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
