import {
    createServer,
    serverQueries,
    serverSchema,
} from '@/features/servers/admin/api.ts'
import PresetPicker from '@/features/servers/presets/components/PresetPicker.tsx'
import { getApiErrorMessage } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconArrowRight } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { useNavigate } from '@tanstack/react-router'
import { useForm, useWatch } from 'react-hook-form'

import { queryClient } from '@/lib/query-client.ts'

import { Button } from '@/components/ui/Button'
import { Form, FormButton } from '@/components/ui/Form'
import { CheckboxForm, InputForm } from '@/components/ui/Forms'
import {
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

import AccountPassword from './AccountPassword'
import CreateError from './CreateError'
import PlacementCard from './PlacementCard'
import ProvisionerFields from './ProvisionerFields'
import {
    type ServerFormInput,
    type ServerFormValues,
    checkImageFits,
    serverErrors,
    serverFormDefaults,
    stashServerDraft,
    toCreateValues,
} from './form'
import ImagePicker from './pickers/ImagePicker'
import UserPicker from './pickers/UserPicker'
import useHostnameFromName from './use-hostname-from-name'
import useStartFollowsDeferral from './use-start-follows-deferral'

/**
 * Where a rejected request's errors show in the quick dialog, which only has
 * the owner, name, preset, image, password and placement on screen. Anything
 * about capacity, the storage or the bridge is about where the server lands.
 */
const quickField = (
    key: string,
    message: string,
    values: ServerFormInput
): [string, string] => {
    if (key === 'name' || key === 'hostname') return ['name', message]
    if (key === 'user_id') return ['userId', message]
    if (key === 'image_uuid') return ['imageUuid', message]
    if (key === 'account_password') return ['accountPassword', message]
    if (key.startsWith('provisioner_fields.')) {
        return [
            `provisionerFields.${key.slice('provisioner_fields.'.length)}`,
            message,
        ]
    }
    if (
        key.startsWith('limits.bandwidth') ||
        key.startsWith('limits.speed_limit') ||
        key.startsWith('limits.backups')
    ) {
        return ['presetUuid', message]
    }
    // Storage and bridge are left for the panel to pick; an error on one that
    // wasn't sent means it found neither with room on this node.
    if (
        (key === 'storage_id' && !values.storageId) ||
        (key === 'limits.network_interface_id' && !values.networkInterfaceId)
    ) {
        return [
            'nodeId',
            t`No storage or bridge on this node has room for this server.`,
        ]
    }

    return ['nodeId', message]
}

/**
 * The image and its password, or, once a preset hands the choice to the owner,
 * the box that says so. Unticking it asks for an image after all.
 */
const OperatingSystemFields = () => {
    const deferredOsSelection = useWatch({ name: 'deferredOsSelection' })
    useStartFollowsDeferral()

    if (deferredOsSelection) {
        return (
            <CheckboxForm
                name={'deferredOsSelection'}
                label={t`Let the owner choose the OS`}
            />
        )
    }

    return (
        <>
            <ImagePicker />
            <AccountPassword />
            <ProvisionerFields />
        </>
    )
}

interface Props {
    onDone: () => void
}

const QuickForm = ({ onDone }: Props) => {
    const navigate = useNavigate()
    const form = useForm<ServerFormInput, unknown, ServerFormValues>({
        resolver: zodResolver(serverSchema),
        defaultValues: serverFormDefaults,
    })
    const create = useMutation({
        mutationFn: (data: ServerFormValues) =>
            createServer(toCreateValues(data)),
    })

    useHostnameFromName(form)

    const submit = async (data: ServerFormValues) => {
        if (!checkImageFits(form.getValues(), form.setError)) return

        try {
            await create.mutateAsync(data)
            toast.add({ title: t`Server created`, type: 'success' })
            onDone()
            void queryClient.invalidateQueries({
                queryKey: serverQueries.lists(),
            })
        } catch (e) {
            const errors = Object.entries(serverErrors(e))

            if (errors.length === 0) {
                form.setError('root', {
                    type: 'server',
                    message: getApiErrorMessage(e, ''),
                })
                console.error(e)

                return
            }

            const shown = new Set<string>()
            for (const [key, messages] of errors) {
                const [field, message] = quickField(
                    key,
                    messages[0] ?? '',
                    form.getValues()
                )
                if (shown.has(field)) continue

                shown.add(field)
                form.setError(field as keyof ServerFormInput, {
                    type: 'server',
                    message,
                })
            }
        }
    }

    // The hostname is made from the name here, so a name with nothing a
    // hostname can hold is where that error belongs.
    const invalid = () => {
        const { errors } = form.formState

        if (errors.hostname && !errors.name) {
            form.setError('name', {
                type: 'manual',
                message: t`Must contain a letter or digit`,
            })
        }
    }

    const moreOptions = () => {
        stashServerDraft(form.getValues())
        onDone()
        navigate({ to: '/admin/servers/create' })
    }

    return (
        <Form {...form}>
            <form
                noValidate
                onSubmit={form.handleSubmit(submit, invalid)}
                className={'contents'}
            >
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>New server</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                    <div className={'grid grid-cols-1 gap-4 sm:grid-cols-2'}>
                        <UserPicker />
                        <InputForm
                            name={'name'}
                            technical
                            label={t`Server name`}
                            autoComplete={'off'}
                        />
                    </div>
                    <PresetPicker />
                    <OperatingSystemFields />
                    <PlacementCard />
                    {form.formState.errors.root && (
                        <CreateError
                            reason={form.formState.errors.root.message}
                        />
                    )}
                </ResponsiveDialogBody>
                <ResponsiveDialogFooter
                    secondary={
                        <Button
                            type={'button'}
                            variant={'ghost'}
                            // Text in line with the fields; the drawer centers it.
                            className={
                                'in-data-[slot=dialog-footer]:-ml-2 in-data-[slot=dialog-footer]:px-2'
                            }
                            onClick={moreOptions}
                        >
                            <Trans>More options</Trans>
                            <IconArrowRight className={'size-[15px]'} />
                        </Button>
                    }
                >
                    <ResponsiveDialogClose
                        render={
                            <Button type={'button'} variant={'ghost'}>
                                <Trans>Cancel</Trans>
                            </Button>
                        }
                    />
                    <FormButton pendingLabel={t`Creating`}>
                        <Trans>Create server</Trans>
                    </FormButton>
                </ResponsiveDialogFooter>
            </form>
        </Form>
    )
}

/** The quick New server dialog (NewServerQuick board). */
const NewServerDialog = ({ onDone }: Props) => (
    <ResponsiveDialogContent>
        <QuickForm onDone={onDone} />
    </ResponsiveDialogContent>
)

export default NewServerDialog
