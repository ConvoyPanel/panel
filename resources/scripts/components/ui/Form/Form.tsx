import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import type { AdminPermission } from '@/features/roles/types.ts'
import {
    type FieldValues,
    FormProvider,
    type FormProviderProps,
    type UseFormReturn,
    useFormState,
} from 'react-hook-form'

import { DiscardGuard } from '@/components/ui/Dialog/dismissal.ts'

import { FormAccessProvider } from './form-access.ts'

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
 *
 * With a `permission`, an admin whose role lacks it can read the form: its
 * fields are disabled and its `FormButton` is left out.
 */
const Form = <
    Values extends FieldValues,
    Context = unknown,
    Transformed = Values,
>({
    children,
    permission,
    ...form
}: FormProviderProps<Values, Context, Transformed> & {
    permission?: AdminPermission
}) => (
    <FormAccessProvider value={useAdminPermission(permission)}>
        <FormProvider {...form}>
            <FormGuard form={form} />
            {children}
        </FormProvider>
    </FormAccessProvider>
)

export default Form
