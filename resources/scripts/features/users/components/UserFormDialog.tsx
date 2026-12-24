import { useUser as useCurrentUser } from '@/features/auth/api.ts'
import { useAdminRoles } from '@/features/roles/api.ts'
import {
    type AdminRole,
    adminPermissionLabels,
} from '@/features/roles/types.ts'
import MailNotConfiguredAlert, {
    useMailConfigured,
} from '@/features/settings/components/MailNotConfiguredAlert.tsx'
import {
    type UserInvite,
    createUser,
    updateUser,
} from '@/features/users/api.ts'
import InviteLinkDialog from '@/features/users/components/InviteLinkDialog.tsx'
import { canAssignRole } from '@/features/users/reach.ts'
import {
    type UserInput,
    createUserSchema,
    updateUserSchema,
} from '@/features/users/types.ts'
import type { AdminUser } from '@/types/admin/user.ts'
import { setFormError } from '@/utils/http.ts'
import { listSeparator } from '@/utils/list.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { i18n } from '@lingui/core'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import ConfirmWithAuthDialog from '@/components/ui/Dialog/ConfirmWithAuthDialog.tsx'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm, SelectForm } from '@/components/ui/Forms'
import NewPasswordForm from '@/components/ui/Password/NewPasswordForm.tsx'
import PasswordStrengthIndicator from '@/components/ui/Password/PasswordStrengthIndicator.tsx'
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

/** A save that hands out an admin role, held until the admin confirms it. */
interface RoleGrant {
    data: UserInput
    role: AdminRole
}

const describeRole = ({ name, isSuperadmin, permissions }: AdminRole) => {
    if (isSuperadmin)
        return <Trans>Superadmin includes every admin permission.</Trans>

    const permissionList = permissions
        .map(permission => i18n._(adminPermissionLabels[permission]))
        .join(listSeparator())

    return (
        <Trans>
            <bdi>{name}</bdi> includes: {permissionList}.
        </Trans>
    )
}

interface Props {
    /** The account being edited, `'new'` for the create flow, `null` when closed. */
    user: AdminUser | 'new' | null
    /** What a new account starts with, such as the text a picker was searched for. */
    initial?: Pick<UserInput, 'name' | 'email'>
    /** The signed-in admin, so the form can refuse to lock them out of their own panel. */
    currentUserId: number | undefined
    close: () => void
    refresh: () => Promise<unknown>
    /** Called as soon as the account exists, before an invite link is shown. */
    onCreated?: (user: AdminUser) => void
}

/**
 * One dialog for both create and edit, the way AnchorFormDialog is: the questions are the same
 * either way, and only the password differs — a new account has to be given one, an existing
 * account already has one, so a blank box leaves it untouched.
 */
const UserFormDialog = ({
    user,
    initial,
    currentUserId,
    close,
    refresh,
    onCreated,
}: Props) => {
    const { t } = useLingui()
    const current = user === 'new' ? null : user
    const currentName = current?.name
    const { data: roles } = useAdminRoles()
    const { data: me } = useCurrentUser()
    const isMailConfigured = useMailConfigured()

    // Mirrors the server's guard in Admin\UserController::update. Enforced there because it has
    // to be; shown here because a control that will be rejected should not look available.
    const cannotChangeOwnRole = current !== null && current.id === currentUserId

    // A guest exists only to hold a shared server. The server refuses the combination too; this
    // keeps the form from offering it.
    const isGuest = current?.type === 'guest'

    const form = useForm<UserInput>({
        resolver: zodResolver(current ? updateUserSchema : createUserSchema),
        values: {
            name: current?.name ?? initial?.name ?? '',
            email: current?.email ?? initial?.email ?? '',
            type: current?.type ?? 'standard',
            adminRoleId: current?.adminRole ? String(current.adminRole.id) : '',
            externalId: current?.externalId ?? '',
            password: '',
        },
    })

    // Only the roles the server lets this admin hand out (App\Policies\UserPolicy), plus the
    // one the account already holds, so the select can still show it.
    const roleItems = [
        { value: '', label: t`No admin access` },
        ...(roles ?? [])
            .filter(
                role =>
                    canAssignRole(me, role) ||
                    role.id === current?.adminRole?.id
            )
            .map(role => ({
                value: String(role.id),
                label: role.name,
            })),
    ]

    // Held rather than toasted: the link is the only copy that will ever exist, and a toast
    // that slides away four seconds after an admin's eyes moved is not somewhere to put it.
    const [invite, setInvite] = useState<UserInvite | null>(null)

    const save = useMutation({
        mutationFn: async (data: UserInput) => {
            if (current)
                return {
                    user: await updateUser(current.id, data),
                    invite: null,
                }

            return createUser(data)
        },
    })

    // Granting a role, or swapping one for another, waits on a second look and a confirmed
    // identity; the server refuses it without the latter (ResolvesAdminRole). Taking a role away
    // saves straight through.
    const [grant, setGrant] = useState<RoleGrant | null>(null)
    const initialRoleId = current?.adminRole ? String(current.adminRole.id) : ''

    const submit = async (data: UserInput) => {
        const role =
            data.adminRoleId !== '' && data.adminRoleId !== initialRoleId
                ? roles?.find(role => String(role.id) === data.adminRoleId)
                : undefined

        if (role) {
            setGrant({ data, role })

            return
        }

        await persist(data)
    }

    const persist = async (data: UserInput) => {
        try {
            const result = await save.mutateAsync(data)
            if (!current) onCreated?.(result.user)
            await refresh()

            // An invited account leaves the dialog open on the link. Closing straight into a
            // toast would throw away the one thing the admin now has to pass on.
            if (result.invite) {
                setInvite(result.invite)

                return
            }

            toast.add({
                title: current ? t`User updated` : t`User created`,
                type: 'success',
            })
            close()
        } catch (error) {
            setFormError(form, error, t`Couldn't save the user`)
        }
    }

    const dismiss = () => {
        setInvite(null)
        close()
    }

    const password = form.watch('password')

    return (
        <>
            <ResponsiveDialog
                // The link takes over once the account exists.
                open={user !== null && invite === null}
                onOpenChange={open => !open && dismiss()}
            >
                <ResponsiveDialogContent>
                    <ResponsiveDialogHeader>
                        <ResponsiveDialogTitle>
                            {current ? (
                                <Trans>
                                    Edit <bdi>{currentName}</bdi>
                                </Trans>
                            ) : (
                                <Trans>Add user</Trans>
                            )}
                        </ResponsiveDialogTitle>
                    </ResponsiveDialogHeader>
                    <Form {...form}>
                        <form
                            noValidate
                            onSubmit={event => {
                                // Opened from a server's Owner field, this form
                                // would submit the one it's rendered in as well.
                                event.stopPropagation()
                                void form.handleSubmit(submit)(event)
                            }}
                            className={'contents'}
                        >
                            <ResponsiveDialogBody
                                className={'flex flex-col gap-4'}
                            >
                                {/* Only on create: an existing account's owner has
                                already been told how to sign in, and the warning
                                belongs where the cost is incurred rather than on
                                every visit to this dialog. */}
                                {current === null && (
                                    <MailNotConfiguredAlert>
                                        {t`Nothing will be emailed to this account.`}
                                    </MailNotConfiguredAlert>
                                )}
                                <InputForm
                                    name={'name'}
                                    label={t`Name`}
                                    autoComplete={'off'}
                                />
                                <InputForm
                                    name={'email'}
                                    label={t`Email`}
                                    type={'email'}
                                    autoComplete={'off'}
                                />
                                <InputForm
                                    name={'externalId'}
                                    technical
                                    label={t`External ID`}
                                    autoComplete={'off'}
                                />
                                <NewPasswordForm
                                    name={'password'}
                                    label={t`Password`}
                                    use={'account'}
                                    description={
                                        current
                                            ? cannotChangeOwnRole
                                                ? t`Leave blank to keep the current password.`
                                                : t`Leave blank to keep the current password. A new one signs the account out everywhere and deletes its API keys.`
                                            : isMailConfigured === false
                                              ? t`Leave blank to get an invite link that you send yourself.`
                                              : t`Leave blank to send an invite instead.`
                                    }
                                />
                                {/* Only once there is something to grade: on an edit
                                the field is usually left alone, and a column of
                                red crosses under an empty box reads as a
                                failure rather than as guidance. */}
                                {password !== '' && (
                                    <PasswordStrengthIndicator
                                        password={password}
                                    />
                                )}
                                <SelectForm
                                    name={'adminRoleId'}
                                    label={t`Admin role`}
                                    items={roleItems}
                                    disabled={cannotChangeOwnRole || isGuest}
                                    description={
                                        isGuest
                                            ? t`A guest account can't administer the panel.`
                                            : undefined
                                    }
                                />
                                {current !== null && (
                                    <SelectForm
                                        name={'type'}
                                        label={t`Account`}
                                        items={[
                                            {
                                                value: 'standard',
                                                label: t`Customer`,
                                            },
                                            { value: 'guest', label: t`Guest` },
                                        ]}
                                        description={t`A guest only reaches servers shared with it and can't own one.`}
                                    />
                                )}
                                {cannotChangeOwnRole && (
                                    <Alert variant={'warning'}>
                                        <AlertDescription>
                                            <Trans>
                                                You can't change the role of the
                                                account you're signed in as.
                                                Another administrator can do it
                                                for you.
                                            </Trans>
                                        </AlertDescription>
                                    </Alert>
                                )}
                            </ResponsiveDialogBody>
                            <ResponsiveDialogFooter>
                                <ResponsiveDialogClose
                                    render={
                                        <Button
                                            variant={'ghost'}
                                            type={'button'}
                                        >
                                            <Trans>Cancel</Trans>
                                        </Button>
                                    }
                                />
                                <FormButton>
                                    {current ? t`Save` : t`Add user`}
                                </FormButton>
                            </ResponsiveDialogFooter>
                        </form>
                    </Form>

                    {/* Nested inside the form's popup so Base UI stacks it, and
                    the identity prompt in turn stacks on top of it. A failed
                    save reports into the form, so this closes either way. */}
                    <ConfirmWithAuthDialog
                        subject={grant}
                        onClose={() => setGrant(null)}
                        title={({
                            data: { name: userName },
                            role: { name: roleName },
                        }) => (
                            <Trans>
                                Assign <bdi>{roleName}</bdi> to{' '}
                                <bdi>{userName}</bdi>?
                            </Trans>
                        )}
                        description={({ role }) => describeRole(role)}
                        confirmText={t`Assign role`}
                        onConfirm={({ data }) => persist(data)}
                    />
                </ResponsiveDialogContent>
            </ResponsiveDialog>
            <InviteLinkDialog
                invite={invite}
                title={t`Account created`}
                onClose={dismiss}
            />
        </>
    )
}

export default UserFormDialog
