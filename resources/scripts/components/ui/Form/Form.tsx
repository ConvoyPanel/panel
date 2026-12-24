import {
    type FieldValues,
    FormProvider,
    type FormProviderProps,
    type UseFormReturn,
    useFormState,
} from 'react-hook-form'

import { DiscardGuard } from '@/components/ui/Dialog/dismissal.ts'

const FormGuard = <Values extends FieldValues, Context, Transformed>({
    form: { control, reset },
}: {
    form: Omit<UseFormReturn<Values, Context, Transformed>, 'subscribe'>
}) => {
    const { isDirty } = useFormState({ control })

    return <DiscardGuard isDirty={isDirty} reset={() => reset()} />
}

/**
 * Gives the fields inside it their form. In a dialog, it also has the dialog
 * ask before it throws away what was typed, and reset the form to its default
 * values after closing.
 */
const Form = <
    Values extends FieldValues,
    Context = unknown,
    Transformed = Values,
>({
    children,
    ...form
}: FormProviderProps<Values, Context, Transformed>) => (
    <FormProvider {...form}>
        <FormGuard form={form} />
        {children}
    </FormProvider>
)

export default Form
