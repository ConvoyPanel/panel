import {
    createAdminRole,
    roleQueries,
    updateAdminRole,
} from '@/features/roles/api.ts'
import {
    type AdminPermission,
    type AdminRole,
    type AdminRoleInput,
    adminPermissionDescriptions,
    adminPermissionGroups,
    adminPermissionLabels,
    adminRoleSchema,
} from '@/features/roles/types.ts'
import { cn } from '@/utils'
import { handleFormErrors, hasFieldErrorsOutside } from '@/utils/http.ts'
import { listSeparator } from '@/utils/list.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { i18n } from '@lingui/core'
import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { useState } from 'react'
import { useForm, useFormContext } from 'react-hook-form'

import { queryClient } from '@/lib/query-client.ts'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import { Checkbox } from '@/components/ui/Checkbox'
import ConfirmWithAuthDialog from '@/components/ui/Dialog/ConfirmWithAuthDialog.tsx'
import { choiceCard } from '@/components/ui/Field/field-styles.ts'
import {
    Form,
    FormButton,
    FormDescription,
    FormItem,
    FormLabel,
} from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

/**
 * What the dialog is doing. `'new'` opens an empty form; a role opens it for editing; a role plus
 * `duplicate` opens an empty-named copy of it, which is how an operator who needs Support plus
 * Network gets there without reassembling ten permissions from memory.
 */
export type RoleDialogTarget =
    | { mode: 'new' }
    | { mode: 'edit'; role: AdminRole }
    | { mode: 'duplicate'; role: AdminRole }

/** A save that adds permissions to a role people hold, held until the admin confirms it. */
interface Widening {
    data: AdminRoleInput
    role: AdminRole
    added: AdminPermission[]
}

const describeWidening = ({ role, added }: Widening) => {
    const held = role.usersCount ?? 0

    const permissions = added
        .map(permission => i18n._(adminPermissionLabels[permission]))
        .join(listSeparator())

    return plural(held, {
        one: `# account holds this role and will get: ${permissions}.`,
        other: `# accounts hold this role and will get: ${permissions}.`,
    })
}

interface Props {
    target: RoleDialogTarget | null
    close: () => void
}

const PermissionPicker = () => {
    const { i18n } = useLingui()
    const form = useFormContext<AdminRoleInput>()
    const selected = form.watch('permissions') ?? []

    const toggle = (permission: AdminPermission, checked: boolean) =>
        form.setValue(
            'permissions',
            checked
                ? [...selected, permission]
                : selected.filter(value => value !== permission),
            { shouldDirty: true }
        )

    return (
        <div className={'flex flex-col gap-4'}>
            {adminPermissionGroups.map(group => (
                <fieldset
                    key={group.label.id}
                    className={'flex flex-col gap-2'}
                >
                    <legend
                        className={
                            'text-hint text-muted-foreground mb-2 font-medium'
                        }
                    >
                        {i18n._(group.label)}
                    </legend>
                    <div className={'grid gap-2 @md:grid-cols-2'}>
                        {group.permissions.map(permission => {
                            const description =
                                adminPermissionDescriptions[permission]

                            return (
                                // The boxed choice card (CheckboxForm's look):
                                // these are a list of values, not one field each,
                                // so the card is built here around one array.
                                <FormItem
                                    key={permission}
                                    className={cn(
                                        choiceCard,
                                        'flex-row items-start gap-2.5 px-3 py-[11px]'
                                    )}
                                >
                                    <Checkbox
                                        id={`permission-${permission}`}
                                        className={'mt-0.5'}
                                        checked={selected.includes(permission)}
                                        onCheckedChange={checked =>
                                            toggle(permission, checked === true)
                                        }
                                        readOnly={form.formState.isSubmitting}
                                    />
                                    <div
                                        className={
                                            'flex min-w-0 flex-col gap-0.5'
                                        }
                                    >
                                        <FormLabel
                                            htmlFor={`permission-${permission}`}
                                            className={'text-sm'}
                                        >
                                            {i18n._(
                                                adminPermissionLabels[
                                                    permission
                                                ]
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
                </fieldset>
            ))}
        </div>
    )
}

const RoleFormDialog = ({ target, close }: Props) => {
    const { t } = useLingui()
    const role = target && target.mode !== 'new' ? target.role : null
    const editing = target?.mode === 'edit' ? target.role : null
    const roleName = role?.name

    const form = useForm<AdminRoleInput>({
        resolver: zodResolver(adminRoleSchema),
        values: {
            name:
                target?.mode === 'duplicate'
                    ? t`${roleName} copy`
                    : (editing?.name ?? ''),
            description: role?.description ?? null,
            permissions: role?.permissions ?? [],
        },
    })

    const { mutateAsync: save } = useMutation({
        mutationFn: (data: AdminRoleInput) =>
            editing
                ? updateAdminRole(editing.uuid, data)
                : createAdminRole(data),
    })

    // Adding a permission to a role people hold widens all of their access at once, so it
    // waits on a second look and a confirmed identity; the server refuses it without the latter
    // (AdminRoleFormRequest). Removing one, or editing a role nobody holds, saves straight through.
    const [widening, setWidening] = useState<Widening | null>(null)

    const submit = async (data: AdminRoleInput) => {
        const added = editing
            ? data.permissions.filter(
                  permission => !editing.permissions.includes(permission)
              )
            : []

        if (editing && added.length > 0 && (editing.usersCount ?? 0) > 0) {
            setWidening({ data, role: editing, added })

            return
        }

        await persist(data)
    }

    const persist = async (data: AdminRoleInput) => {
        try {
            await save(data)
            await queryClient.invalidateQueries({ queryKey: roleQueries.all() })

            toast.add({
                title: editing ? t`Role updated` : t`Role created`,
                type: 'success',
            })
            close()
        } catch (error) {
            // The permission picker has no field error.
            if (
                !handleFormErrors(error, form.setError) ||
                hasFieldErrorsOutside(error, ['name', 'description'])
            ) {
                toast.add({ title: t`Couldn't save the role`, type: 'error' })
            }
        }
    }

    return (
        <ResponsiveDialog
            open={target !== null}
            onOpenChange={open => !open && close()}
        >
            <ResponsiveDialogContent
                // The permissions scroll between the title and the buttons.
                className={
                    '@container sm:max-w-2xl md:flex md:flex-col md:overflow-hidden'
                }
            >
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        {editing ? (
                            <Trans>
                                Edit <bdi>{roleName}</bdi>
                            </Trans>
                        ) : (
                            <Trans>Add role</Trans>
                        )}
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form
                        onSubmit={form.handleSubmit(submit)}
                        className={'contents'}
                    >
                        <ResponsiveDialogBody
                            // 4px of room for the fields' focus ring, which the
                            // scroll box would cut off.
                            className={
                                'relative flex flex-col gap-4 md:-m-1 md:min-h-0 md:overflow-y-auto md:p-1'
                            }
                        >
                            <InputForm
                                name={'name'}
                                label={t`Name`}
                                autoComplete={'off'}
                            />
                            <InputForm
                                name={'description'}
                                label={t`Description`}
                                autoComplete={'off'}
                            />
                            {editing?.isSystem ? (
                                <Alert>
                                    <AlertDescription>
                                        <Trans>
                                            A built-in role's permissions are
                                            fixed. Duplicate it to change them.
                                        </Trans>
                                    </AlertDescription>
                                </Alert>
                            ) : (
                                <PermissionPicker />
                            )}
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton>
                                {editing ? t`Save` : t`Add role`}
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>

                {/* Nested inside the form's popup so Base UI stacks it, and
                    the identity prompt in turn stacks on top of it. A failed
                    save reports into the form, so this closes either way. */}
                <ConfirmWithAuthDialog
                    subject={widening}
                    onClose={() => setWidening(null)}
                    title={({ role: { name } }) => (
                        <Trans>
                            Add permissions to <bdi>{name}</bdi>?
                        </Trans>
                    )}
                    description={describeWidening}
                    confirmText={t`Add permissions`}
                    onConfirm={({ data }) => persist(data)}
                />
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default RoleFormDialog
