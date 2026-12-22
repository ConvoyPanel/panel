import type { ProvisionerField } from '@/features/provisioners/types.ts'
import { isolate } from '@/utils/bidi.ts'
import { useLingui } from '@lingui/react/macro'

import { FieldGroup } from '@/components/ui/Field'
import { InputForm } from '@/components/ui/Forms'

interface Props {
    fields: ProvisionerField[]
}

/**
 * One input per value the image's provisioners ask for, under
 * `provisionerFields.<key>`. The key is snake_case and stays that way: it is
 * what the request sends and what the script's variable is named after.
 */
const ProvisionerFieldInputs = ({ fields }: Props) => {
    const { t } = useLingui()

    return (
        <FieldGroup>
            {fields.map(field => {
                const label = isolate(field.label)

                return (
                    <InputForm
                        key={field.key}
                        name={`provisionerFields.${field.key}`}
                        label={field.required ? label : t`${label} (optional)`}
                        autoComplete={'off'}
                        maxLength={1000}
                    />
                )
            })}
        </FieldGroup>
    )
}

export default ProvisionerFieldInputs
