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
import { useState } from 'react'
import { type FieldErrors, useForm, useWatch } from 'react-hook-form'

import { queryClient } from '@/lib/query-client.ts'

import { Button } from '@/components/ui/Button'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import {
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'

import CreatedServer, {
    type CreatedServerInfo,
    createdServer,
} from './CreatedServer'
import LoginFields from './LoginFields'
import PlacementCard from './PlacementCard'
import ProvisionerFields from './ProvisionerFields'
import {
    type ServerFormInput,
    type ServerFormValues,
    anotherServer,
    checkImageFits,
    serverErrors,
    serverFormDefaults,
    stashServerDraft,
    toCreateValues,
} from './form'
import ImagePicker from './pickers/ImagePicker'
import UserPicker from './pickers/UserPicker'
import useHostnameFromName from './use-hostname-from-name'
import usePlacement from './use-placement'
import useStartFollowsDeferral from './use-start-follows-deferral'

/**
 * Where a rejected request's errors show in the quick dialog, which only has
 * the owner, name, preset, image, password and placement on screen. Anything
 * about capacity, the storage or the network is about where the server lands.
 */
const quickField = (key: string): string => {
    if (key === 'name' || key === 'hostname') return 'name'
    if (key === 'user_id') return 'userId'
    if (key === 'image_uuid') return 'imageUuid'
    if (key === 'account_password') return 'accountPassword'
    if (key.startsWith('ssh_keys')) return 'sshKey'
    if (key.startsWith('provisioner_fields.')) {
        return `provisionerFields.${key.slice('provisioner_fields.'.length)}`
    }
    if (
        key.startsWith('limits.bandwidth') ||
        key.startsWith('limits.speed_limit') ||
        key.startsWith('limits.backups')
    ) {
        return 'presetUuid'
    }
    if (key === 'limits.vlan_tag') return 'vlanTag'

    return 'nodeId'
}

/** The image and how to sign in, or that the owner chooses. */
const OperatingSystemFields = () => {
    const deferredOsSelection = useWatch({ name: 'deferredOsSelection' })
    useStartFollowsDeferral()

    return (
        <>
            <ImagePicker />
            {!deferredOsSelection && (
                <>
                    <LoginFields />
                    <ProvisionerFields />
                </>
            )}
        </>
    )
}

interface Props {
    onDone: () => void
}

const QuickForm = ({ onDone }: Props) => {
    const navigate = useNavigate()
    const [created, setCreated] = useState<CreatedServerInfo | null>(null)
    const form = useForm<ServerFormInput, unknown, ServerFormValues>({
        resolver: zodResolver(serverSchema),
        defaultValues: serverFormDefaults,
    })
    const create = useMutation({
        mutationFn: (data: ServerFormValues) =>
            createServer(toCreateValues(data)),
    })

    useHostnameFromName(form)
    const { asksForNetwork } = usePlacement(form.control)

    /** Between several networks the panel can't choose. */
    const flagNetwork = () => {
        if (asksForNetwork) {
            form.setError('vlanTag', {
                type: 'manual',
                message: t`Choose a network`,
            })
        }

        return asksForNetwork
    }

    const submit = async (data: ServerFormValues) => {
        if (flagNetwork()) return
        if (!checkImageFits(form.getValues(), form.setError)) return

        try {
            setCreated(createdServer(await create.mutateAsync(data), data))
            // Its placement as well: the addresses it took are gone.
            void queryClient.invalidateQueries({
                queryKey: serverQueries.all(),
            })
        } catch (e) {
            const errors = Object.entries(serverErrors(e))

            if (errors.length === 0) {
                form.setError('root.server', {
                    type: 'server',
                    message: getApiErrorMessage(
                        e,
                        t`Couldn't create the server`
                    ),
                })
                console.error(e)

                return
            }

            const shown = new Set<string>()
            for (const [key, messages] of errors) {
                const field = quickField(key)
                if (shown.has(field)) continue

                shown.add(field)
                form.setError(field as keyof ServerFormInput, {
                    type: 'server',
                    message: messages[0] ?? '',
                })
            }
        }
    }

    // The hostname is made from the name here, so a name with nothing a
    // hostname can hold is where that error belongs.
    const invalid = (errors: FieldErrors<ServerFormInput>) => {
        flagNetwork()
        if (!errors.hostname) return
        if (!errors.name) {
            form.setError('name', {
                type: 'manual',
                message: t`Must contain a letter or digit`,
            })
        }
        form.clearErrors('hostname')
    }

    const moreOptions = () => {
        stashServerDraft(form.getValues())
        onDone()
        navigate({ to: '/admin/servers/create' })
    }

    if (created) {
        return (
            <CreatedServer
                server={created}
                onDone={onDone}
                onAnother={() => {
                    form.reset(anotherServer(form.getValues()))
                    setCreated(null)
                }}
            />
        )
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
