import {
    type ServerPermission,
    permissionDescriptions,
    permissionGroups,
    permissionLabels,
} from '@/features/subusers/types.ts'
import { useLingui } from '@lingui/react/macro'
import { useFormContext } from 'react-hook-form'

import { Checkbox } from '@/components/ui/Checkbox'
import { FormDescription, FormItem, FormLabel } from '@/components/ui/Form'
import { Label } from '@/components/ui/Label'

/**
 * What a permission is no use without: the page its button is on. Ticking it
 * ticks that one too, and holds it.
 */
const needs: Partial<Record<ServerPermission, ServerPermission>> = {
    'console.configure': 'console.session',
    'backup.create': 'backup.read',
    'backup.restore': 'backup.read',
    'backup.delete': 'backup.read',
    'backup.schedule': 'backup.read',
    'firewall.update': 'firewall.read',
}

interface Props {
    /** The form field holding the selected permission values. */
    name: string
}

/**
 * The permission checklist, grouped the way the server's own sidebar is.
 *
 * Not `CheckboxForm` per permission: that component owns one boolean field each, and this is one
 * array field with twenty boxes over it. The box itself is the same boxed card, so the picker
 * reads like the ones in the create wizards rather than like a new pattern.
 */
const PermissionPicker = ({ name }: Props) => {
    const { i18n } = useLingui()
    const form = useFormContext()
    const selected: ServerPermission[] = form.watch(name) ?? []

    const toggle = (permission: ServerPermission, checked: boolean) => {
        const needed = checked ? needs[permission] : undefined

        form.setValue(
            name,
            checked
                ? [
                      ...new Set([
                          ...selected,
                          permission,
                          ...(needed ? [needed] : []),
                      ]),
                  ]
                : selected.filter(value => value !== permission),
            { shouldDirty: true }
        )
    }

    const isHeld = (permission: ServerPermission) =>
        selected.includes(permission) &&
        selected.some(value => needs[value] === permission)

    return (
        <div className={'flex flex-col gap-4'}>
            {permissionGroups.map(group => (
                <div key={group.label.id} className={'flex flex-col gap-2'}>
                    <Label className={'text-muted-foreground text-xs'}>
                        {i18n._(group.label)}
                    </Label>
                    <div className={'grid gap-2 @md:grid-cols-2'}>
                        {group.permissions.map(permission => {
                            const description =
                                permissionDescriptions[permission]

                            return (
                                <FormItem
                                    key={permission}
                                    className={
                                        'flex-row items-start gap-3 rounded-lg border p-3 shadow-xs'
                                    }
                                >
                                    <Checkbox
                                        id={`${name}-${permission}`}
                                        checked={selected.includes(permission)}
                                        onCheckedChange={checked =>
                                            toggle(permission, checked === true)
                                        }
                                        disabled={isHeld(permission)}
                                        readOnly={form.formState.isSubmitting}
                                    />
                                    <div
                                        className={
                                            'flex flex-col gap-1 leading-none'
                                        }
                                    >
                                        <FormLabel
                                            htmlFor={`${name}-${permission}`}
                                        >
                                            {i18n._(
                                                permissionLabels[permission]
                                            )}
                                        </FormLabel>
                                        {description && (
                                            <FormDescription>
                                                {i18n._(description)}
                                            </FormDescription>
                                        )}
                                    </div>
                                </FormItem>
                            )
                        })}
                    </div>
                </div>
            ))}
        </div>
    )
}

export default PermissionPicker
