import { useSSHKeys } from '@/features/account/ssh-keys/api.ts'
import AccountPasswordField from '@/features/images/components/AccountPasswordField.tsx'
import { imageLoginAccount } from '@/features/images/login-account.ts'
import { provisionerFieldErrorMapping } from '@/features/provisioners/api.ts'
import ProvisionerFieldInputs from '@/features/provisioners/components/ProvisionerFieldInputs.tsx'
import BuildField, {
    NEWEST_BUILD,
} from '@/features/servers/components/client/Rebuild/BuildField'
import ImageField from '@/features/servers/components/client/Rebuild/ImageField'
import ImageGroupField from '@/features/servers/components/client/Rebuild/ImageGroupField'
import SSHKeysField from '@/features/servers/components/client/Rebuild/SSHKeysField.tsx'
import {
    type ReinstallServerInput,
    reinstallServer,
    reinstallServerSchema,
    serverQueries,
    useImageGroups,
} from '@/features/servers/detail/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Server, ServerLifecycle } from '@/types/server'
import { getApiErrorReason, handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { useNavigate } from '@tanstack/react-router'
import { useEffect, useMemo, useRef } from 'react'
import { useForm } from 'react-hook-form'

import { Field, FieldGroup, FieldTitle } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { CheckboxForm, InputForm } from '@/components/ui/Forms'
import { toast } from '@/components/ui/Toast'

interface OSSelectionFormProps {
    server: Server
    /** What a failed install was started with. The password isn't kept. */
    initial?: Partial<ReinstallServerInput>
}

const defaultValues: ReinstallServerInput = {
    imageGroupUuid: '',
    imageUuid: '',
    imageVersionUuid: NEWEST_BUILD,
    accountPassword: '',
    accountPasswordConfirmation: '',
    sshKeys: [],
    shouldStartOnCompletion: true,
    provisionerFields: {},
}

/**
 * First-install picker, for a server sitting in DEFERRED_OS_SELECTION. Same
 * fields as the rebuild page and the same request, but no disk to erase yet —
 * hence no destructive framing and no type-the-name confirmation. Rebuilding a
 * live server goes through <RebuildForm /> instead.
 */
const OSSelectionForm = ({ server, initial }: OSSelectionFormProps) => {
    const { t } = useLingui()
    const navigate = useNavigate()
    const mutateServer = useQueryMutator<Server>(
        serverQueries.detail(server.uuid).queryKey
    )
    const {
        data: imageGroups,
        isError: imageGroupsFailed,
        refetch: refetchImageGroups,
    } = useImageGroups(server.uuid)

    const form = useForm<ReinstallServerInput>({
        resolver: zodResolver(reinstallServerSchema),
        defaultValues: { ...defaultValues, ...initial },
    })

    const imageGroupUuid = form.watch('imageGroupUuid')
    const imageUuid = form.watch('imageUuid')

    const selectedGroup = useMemo(
        () => imageGroups?.find(group => group.uuid === imageGroupUuid),
        [imageGroups, imageGroupUuid]
    )

    // Choosing something else resets what depended on it. The first values,
    // which can come from a failed install, stay.
    const previous = useRef({ imageGroupUuid, imageUuid })

    useEffect(() => {
        if (previous.current.imageGroupUuid === imageGroupUuid) return

        previous.current.imageGroupUuid = imageGroupUuid
        form.setValue('imageUuid', '')
    }, [imageGroupUuid, form])

    // A key one image asks for must not be sent with another, and nor must a
    // build of it.
    useEffect(() => {
        if (previous.current.imageUuid === imageUuid) return

        previous.current.imageUuid = imageUuid
        form.setValue('provisionerFields', {})
        form.setValue('imageVersionUuid', NEWEST_BUILD)
    }, [imageUuid, form])

    const selectedImage = selectedGroup?.definitions?.find(
        image => image.uuid === imageUuid
    )
    const provisionerFields = selectedImage?.provisionerFields ?? []
    // Windows signs in with a password.
    const { data: accountKeys = [] } = useSSHKeys()
    const takesKeys =
        (accountKeys.length > 0 || !!initial?.sshKeys?.length) &&
        (!selectedImage || imageLoginAccount(selectedImage) !== 'Administrator')

    const { mutateAsync: trigger } = useMutation({
        mutationFn: (data: ReinstallServerInput) =>
            reinstallServer(server.uuid, {
                imageUuid: data.imageUuid,
                imageVersionUuid:
                    data.imageVersionUuid === NEWEST_BUILD
                        ? null
                        : data.imageVersionUuid,
                accountPassword: data.accountPassword,
                sshKeys: takesKeys ? data.sshKeys : undefined,
                shouldStartOnCompletion: data.shouldStartOnCompletion,
                provisionerFields: data.provisionerFields,
            }),
        onSuccess: () => {
            toast.add({
                title: t`The installation started successfully.`,
                type: 'success',
            })
            // Patch the record rather than only invalidating it: the layout
            // swaps to <InstallingServer /> off `lifecycle`, and waiting for
            // the refetch to land leaves this form on screen for a whole round
            // trip. See RebuildForm, which does the same.
            mutateServer(current =>
                current
                    ? { ...current, lifecycle: ServerLifecycle.Installing }
                    : current
            )
            // This screen covers the Outlet wherever the user happens to be,
            // including the rebuild page — so send them to the dashboard, or
            // the install finishing puts them back on a form for the install
            // that just ran. See RebuildForm.
            navigate({
                to: '/servers/$serverUuid',
                params: { serverUuid: server.uuid },
                replace: true,
            })
        },
        onError: e => {
            const mapping = provisionerFieldErrorMapping(e)
            if (handleFormErrors(e, form.setError, mapping)) {
                // The list on screen is older than the refusal: read it again,
                // so an image that is gone can't be picked twice.
                if (form.getFieldState('imageUuid').error) {
                    form.setValue('imageUuid', '')
                    void refetchImageGroups()
                }

                return
            }

            toast.add({
                title: t`Couldn't start the installation.`,
                description: getApiErrorReason(e),
                type: 'error',
            })
        },
    })

    const submit = async (data: ReinstallServerInput) => {
        await trigger(data).catch(() => {})
    }

    return (
        <Form {...form}>
            <form
                noValidate
                onSubmit={form.handleSubmit(submit)}
                className={'flex flex-col gap-4'}
            >
                <FieldGroup>
                    <Field>
                        <FieldTitle>
                            <Trans>Operating system</Trans>
                        </FieldTitle>
                        <ImageGroupField
                            groups={imageGroups}
                            failed={imageGroupsFailed}
                            onRetry={() => refetchImageGroups()}
                        />
                    </Field>

                    {imageGroups?.length !== 0 && (
                        <Field>
                            <FieldTitle>
                                <Trans>Version</Trans>
                            </FieldTitle>
                            <ImageField
                                group={selectedGroup}
                                disk={server.disk}
                            />
                            <BuildField image={selectedImage} />
                        </Field>
                    )}

                    {provisionerFields.length > 0 && (
                        <Field>
                            <FieldTitle>
                                <Trans>Setup</Trans>
                            </FieldTitle>
                            <ProvisionerFieldInputs
                                fields={provisionerFields}
                            />
                        </Field>
                    )}

                    {takesKeys && (
                        <SSHKeysField
                            keys={accountKeys}
                            initial={initial?.sshKeys}
                        />
                    )}
                    <AccountPasswordField
                        image={selectedImage}
                        confirmationName={'accountPasswordConfirmation'}
                    />
                    <InputForm
                        name={'accountPasswordConfirmation'}
                        label={t`Confirm password`}
                        type={'password'}
                        autoComplete={'new-password'}
                    />
                    <CheckboxForm
                        name={'shouldStartOnCompletion'}
                        label={t`Start the server when the install finishes`}
                        description={t`Leave it off to attach an ISO or change settings before the first boot.`}
                    />
                </FieldGroup>

                <FormButton className={'self-end'}>
                    <Trans>Install operating system</Trans>
                </FormButton>
            </form>
        </Form>
    )
}

export default OSSelectionForm
