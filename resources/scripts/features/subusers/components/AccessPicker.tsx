import {
    type AccessLevel,
    accessLevelPermissions,
    accessLevels,
} from '@/features/subusers/access-levels.ts'
import type { SubuserPermissionsInput } from '@/features/subusers/types.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useFormContext } from 'react-hook-form'

import {
    Field,
    FieldContent,
    FieldDescription,
    FieldLabel,
    FieldTitle,
} from '@/components/ui/Field'
import { FormField, FormItem, FormMessage } from '@/components/ui/Form'
import { Label } from '@/components/ui/Label'
import { RadioGroup, RadioGroupItem } from '@/components/ui/RadioGroup'

import PermissionPicker from './PermissionPicker.tsx'

/** How much somebody may do: a level, or each permission when that is Custom. */
const AccessPicker = () => {
    const { i18n, t } = useLingui()
    const form = useFormContext<SubuserPermissionsInput>()

    const pick = (level: AccessLevel) => {
        form.setValue('level', level, {
            shouldDirty: true,
            shouldValidate: true,
        })

        // Custom starts from the level that was picked before it.
        if (level !== 'custom') {
            form.setValue('permissions', accessLevelPermissions[level], {
                shouldDirty: true,
            })
        }
    }

    return (
        <>
            <FormField
                control={form.control}
                name={'level'}
                render={({ field, fieldState }) => (
                    <FormItem>
                        <Label>
                            <Trans>Access</Trans>
                        </Label>
                        <RadioGroup
                            ref={field.ref}
                            aria-label={t`Access`}
                            aria-invalid={fieldState.invalid || undefined}
                            value={field.value ?? ''}
                            onValueChange={value => pick(value as AccessLevel)}
                        >
                            {(Object.keys(accessLevels) as AccessLevel[]).map(
                                level => (
                                    <FieldLabel
                                        key={level}
                                        htmlFor={`access-${level}`}
                                    >
                                        <Field orientation={'horizontal'}>
                                            <RadioGroupItem
                                                id={`access-${level}`}
                                                value={level}
                                            />
                                            <FieldContent>
                                                <FieldTitle>
                                                    {i18n._(
                                                        accessLevels[level]
                                                            .label
                                                    )}
                                                </FieldTitle>
                                                <FieldDescription>
                                                    {i18n._(
                                                        accessLevels[level]
                                                            .description
                                                    )}
                                                </FieldDescription>
                                            </FieldContent>
                                        </Field>
                                    </FieldLabel>
                                )
                            )}
                        </RadioGroup>
                        <FormMessage />
                    </FormItem>
                )}
            />
            {form.watch('level') === 'custom' && (
                <PermissionPicker name={'permissions'} />
            )}
        </>
    )
}

export default AccessPicker
