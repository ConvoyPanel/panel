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
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation } from '@tanstack/react-query'
import { useForm, useFormContext } from 'react-hook-form'

import { queryClient } from '@/lib/query-client.ts'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import { Checkbox } from '@/components/ui/Checkbox'
import {
    Form,
    FormButton,
    FormDescription,
    FormItem,
    FormLabel,
} from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import { choiceCard } from '@/components/ui/Field/field-styles.ts'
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

interface Props {
    target: RoleDialogTarget | null
    close: () => void
}

const PermissionPicker = () => {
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
                <fieldset key={group.label} className={'flex flex-col gap-2'}>
                    <legend
                        className={'text-hint text-muted-foreground mb-2 font-medium'}
                    >
                        {group.label}
                    </legend>
                    <div className={'grid gap-2 @md:grid-cols-2'}>
                        {group.permissions.map(permission => (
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
                                    disabled={form.formState.isSubmitting}
                                />
                                <div className={'flex min-w-0 flex-col gap-0.5'}>
                                    <FormLabel
                                        htmlFor={`permission-${permission}`}
                                        className={'text-sm'}
                                    >
                                        {adminPermissionLabels[permission]}
                                    </FormLabel>
                                    {adminPermissionDescriptions[
                                        permission
                                    ] && (
                                        <FormDescription>
                                            {
                                                adminPermissionDescriptions[
                                                    permission
                                                ]
                                            }
                                        </FormDescription>
                                    )}
                                </div>
                            </FormItem>
                        ))}
                    </div>
                </fieldset>
            ))}
        </div>
    )
}

const RoleFormDialog = ({ target, close }: Props) => {
    const role = target && target.mode !== 'new' ? target.role : null
    const editing = target?.mode === 'edit' ? target.role : null

    const form = useForm<AdminRoleInput>({
        resolver: zodResolver(adminRoleSchema),
        values: {
            name:
                target?.mode === 'duplicate'
                    ? `${role!.name} copy`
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

    const submit = async (data: AdminRoleInput) => {
        try {
            await save(data)
            await queryClient.invalidateQueries({ queryKey: roleQueries.all() })

            toast.add({
                title: editing ? 'Role updated' : 'Role created',
                type: 'success',
            })
            close()
        } catch (error) {
            handleFormErrors(error, form.setError)
            toast.add({ title: "Couldn't save the role", type: 'error' })
        }
    }

    return (
        <ResponsiveDialog
            open={target !== null}
            onOpenChange={open => !open && close()}
        >
            <ResponsiveDialogContent className={'@container sm:max-w-2xl'}>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        {editing ? `Edit ${editing.name}` : 'Add role'}
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form
                        onSubmit={form.handleSubmit(submit)}
                        className={'contents'}
                    >
                        <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                            <InputForm
                                name={'name'}
                                label={'Name'}
                                autoComplete={'off'}
                            />
                            <InputForm
                                name={'description'}
                                label={'Description'}
                                autoComplete={'off'}
                            />
                            {editing?.isSystem ? (
                                <Alert>
                                    <AlertDescription>
                                        A built-in role's permissions are
                                        fixed. Duplicate it to change them.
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
                                        Cancel
                                    </Button>
                                }
                            />
                            <FormButton>
                                {editing ? 'Save' : 'Add role'}
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default RoleFormDialog
