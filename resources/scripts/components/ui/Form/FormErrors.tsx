import { Control, useFormContext, useFormState } from 'react-hook-form'

import { Alert, AlertDescription } from '@/components/ui/Alert'

import { hiddenErrors, useShownFieldChanges } from './shown-fields'

interface Props {
    className?: string
}

const ErrorList = ({ control, className }: Props & { control: Control }) => {
    const { errors } = useFormState({ control })

    useShownFieldChanges()

    const messages = hiddenErrors(control, errors)

    if (messages.length === 0) return null

    return (
        <div className={className}>
            <Alert variant={'destructive'} data-slot={'form-errors'}>
                <AlertDescription>
                    {messages.map(message => (
                        <p key={message}>{message}</p>
                    ))}
                </AlertDescription>
            </Alert>
        </div>
    )
}

/**
 * Why the form wasn't saved, when no field says it: what `setFormError` stored,
 * and errors on values without a field of their own. `ResponsiveDialogFooter`
 * has one above its buttons; a form elsewhere places its own.
 */
const FormErrors = ({ className }: Props) => {
    const form = useFormContext()

    return form && <ErrorList control={form.control} className={className} />
}

export default FormErrors
