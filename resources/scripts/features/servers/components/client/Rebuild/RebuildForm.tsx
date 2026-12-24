import { useIdentityConfirmed } from '@/features/auth/identity/api.ts'
import AccountPasswordField from '@/features/images/components/AccountPasswordField.tsx'
import { imageLabel } from '@/features/images/label.ts'
import { provisionerFieldErrorMapping } from '@/features/provisioners/api.ts'
import ProvisionerFieldInputs from '@/features/provisioners/components/ProvisionerFieldInputs.tsx'
import BuildField, {
    NEWEST_BUILD,
    buildLabel,
} from '@/features/servers/components/client/Rebuild/BuildField'
import ImageField from '@/features/servers/components/client/Rebuild/ImageField'
import ImageGroupField from '@/features/servers/components/client/Rebuild/ImageGroupField'
import RebuildConfirmDialog from '@/features/servers/components/client/Rebuild/RebuildConfirmDialog'
import {
    type ReinstallServerInput,
    reinstallServer,
    reinstallServerSchema,
    serverQueries,
    useImageGroups,
} from '@/features/servers/detail/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Server, ServerLifecycle } from '@/types/server'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason, handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { i18n } from '@lingui/core'
import { plural, t } from '@lingui/core/macro'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import { useMutation, useQuery } from '@tanstack/react-query'
import { useNavigate } from '@tanstack/react-router'
import byteSize from 'byte-size'
import { useEffect, useMemo, useState } from 'react'
import { useForm } from 'react-hook-form'

import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import AuthDialog from '@/components/ui/Dialog/AuthDialog.tsx'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { CheckboxForm, InputForm } from '@/components/ui/Forms'
import { toast } from '@/components/ui/Toast'

interface Props {
    server: Server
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

const gibibytes = (bytes: number) =>
    byteSize(bytes, { units: 'iec' }).toString()

/** What the rebuild erases, with every disk by its size. */
const erasedText = (disks: App.Data.Server.ErasedDiskData[]) => {
    const system = gibibytes(
        (disks.find(disk => disk.isPrimary) ?? disks[0]).size
    )
    const others = disks.filter((disk, index) =>
        disks.some(({ isPrimary }) => isPrimary) ? !disk.isPrimary : index > 0
    )

    if (others.length === 0) {
        return t`Erases the ${system} disk and the firewall’s rules and policies, and ejects a mounted ISO.`
    }

    const sizes = new Intl.ListFormat(i18n.locale).format(
        others.map(disk => gibibytes(disk.size))
    )

    return plural(others.length, {
        one: `Erases the ${system} system disk, the ${sizes} disk and the firewall’s rules and policies, and ejects a mounted ISO.`,
        other: `Erases the ${system} system disk, # other disks (${sizes}) and the firewall’s rules and policies, and ejects a mounted ISO.`,
    })
}

const RebuildForm = ({ server }: Props) => {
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
    // Asked again each time the page opens: a disk can have been added since.
    const { data: preview, isError: previewFailed } = useQuery({
        ...serverQueries.rebuildPreview(server.uuid),
        refetchOnMount: 'always',
    })
    const [isConfirming, setConfirming] = useState(false)

    const form = useForm<ReinstallServerInput>({
        resolver: zodResolver(reinstallServerSchema),
        defaultValues,
    })

    const imageGroupUuid = form.watch('imageGroupUuid')
    const imageUuid = form.watch('imageUuid')
    const imageVersionUuid = form.watch('imageVersionUuid')

    const selectedGroup = useMemo(
        () => imageGroups?.find(group => group.uuid === imageGroupUuid),
        [imageGroups, imageGroupUuid]
    )
    const selectedImageDefinition = selectedGroup?.definitions?.find(
        image => image.uuid === imageUuid
    )

    useEffect(() => {
        form.setValue('imageUuid', '')
    }, [imageGroupUuid, form])

    // A key one image asks for must not be sent with another, and nor must a
    // build of it.
    useEffect(() => {
        form.setValue('provisionerFields', {})
        form.setValue('imageVersionUuid', NEWEST_BUILD)
    }, [imageUuid, form])

    const provisionerFields = selectedImageDefinition?.provisionerFields ?? []

    // Only an older build is named in the confirmation; the newest is assumed.
    const pickedBuild = selectedImageDefinition?.versions?.find(
        version => version.uuid === imageVersionUuid
    )

    const { mutateAsync: trigger, isPending } = useMutation({
        mutationFn: (data: ReinstallServerInput) =>
            reinstallServer(server.uuid, {
                imageUuid: data.imageUuid,
                imageVersionUuid:
                    data.imageVersionUuid === NEWEST_BUILD
                        ? null
                        : data.imageVersionUuid,
                accountPassword: data.accountPassword,
                shouldStartOnCompletion: data.shouldStartOnCompletion,
                provisionerFields: data.provisionerFields,
            }),
        onSuccess: () => {
            setConfirming(false)
            toast.add({
                title: t`The installation started successfully.`,
                type: 'success',
            })
            // The server layout swaps to <InstallingServer /> off `lifecycle`,
            // so patch the cached record rather than only invalidating: the
            // refetch is a whole round trip during which this form is still on
            // screen, which reads as the rebuild not having started at all.
            // RebuildServerAction has already written INSTALLING by the time
            // this response comes back, so the revalidation that follows
            // confirms it rather than correcting it.
            mutateServer(current =>
                current
                    ? { ...current, lifecycle: ServerLifecycle.Installing }
                    : current
            )
            // Leave the rebuild URL behind. The layout covers the Outlet with
            // the install screen either way, but the route underneath is still
            // this form — so the moment the install finishes it reappears, and
            // landing back on "Erase disk and install" reads as though nothing
            // happened. `replace` so Back does not return to it either.
            navigate({
                to: '/servers/$serverUuid',
                params: { serverUuid: server.uuid },
                replace: true,
            })
        },
        onError: e => {
            setConfirming(false)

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

    // Rebuilding erases the disk, so ReinstallServerRequest demands a confirmed
    // identity for it. Ask here rather than letting the submit 403 with only a
    // toast to show for it — same shape as PasswordCard's gate.
    const identityConfirmed = useIdentityConfirmed()
    const [pending, setPending] = useState<ReinstallServerInput | null>(null)

    useEffect(() => {
        if (!pending || !identityConfirmed) return

        const data = pending
        setPending(null)
        // onError already surfaces the failure; nothing awaits this one.
        void trigger(data).catch(() => {})
    }, [pending, identityConfirmed])

    const rebuild = () => {
        const data = form.getValues()

        if (!identityConfirmed) {
            setPending(data)

            return
        }

        void trigger(data).catch(() => {})
    }

    // Without the list, the one disk that is known. The server says the same
    // when its node can't be asked.
    const disks = preview?.erasedDisks.length
        ? preview.erasedDisks
        : [{ size: server.disk, isPrimary: true }]
    const isReady =
        (imageGroups || imageGroupsFailed) && (preview || previewFailed)

    // Submitting opens the confirmation rather than rebuilding, so the fields
    // are validated before anyone is asked to type a server name.
    const confirm = () => setConfirming(true)

    return (
        <Form {...form}>
            <form
                noValidate
                onSubmit={form.handleSubmit(confirm)}
                // The other cards come with the list. How many rows of systems
                // there are isn't known before, so they would move.
                className={cn(
                    'grid grid-cols-1 gap-2 @md:gap-4',
                    !isReady && '*:not-first:hidden'
                )}
            >
                <Card>
                    <CardHeader>
                        <CardTitle>
                            <Trans>Operating system</Trans>
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <ImageGroupField
                            groups={imageGroups}
                            failed={imageGroupsFailed}
                            onRetry={() => refetchImageGroups()}
                        />
                    </CardContent>
                </Card>

                {imageGroups?.length !== 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                <Trans>Version</Trans>
                            </CardTitle>
                        </CardHeader>
                        <CardContent className={'flex flex-col gap-4'}>
                            <ImageField
                                group={selectedGroup}
                                disk={server.disk}
                            />
                            <BuildField image={selectedImageDefinition} />
                        </CardContent>
                    </Card>
                )}

                {provisionerFields.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                <Trans>Setup</Trans>
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <ProvisionerFieldInputs
                                fields={provisionerFields}
                            />
                        </CardContent>
                    </Card>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>
                            <Trans>Password</Trans>
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <FieldGroup>
                            <AccountPasswordField
                                image={selectedImageDefinition}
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
                    </CardContent>
                    {/* What the rebuild destroys and keeps, beside the button
                        that starts it. The confirmation repeats it. */}
                    <CardFooter>
                        <span>
                            {erasedText(disks)}{' '}
                            <Trans>
                                Backups, the ISO library, network settings and
                                the SSH keys set in the panel are kept.
                            </Trans>
                        </span>
                        <FormButton variant={'destructiveOutline'}>
                            <Plural
                                value={disks.length}
                                one={'Erase disk and install'}
                                other={'Erase disks and install'}
                            />
                        </FormButton>
                    </CardFooter>
                </Card>
            </form>

            <RebuildConfirmDialog
                open={isConfirming}
                onOpenChange={setConfirming}
                serverName={server.name}
                disks={disks}
                imageLabel={[
                    selectedImageDefinition &&
                        isolate(
                            imageLabel(
                                selectedGroup?.name,
                                selectedImageDefinition.name
                            )
                        ),
                    pickedBuild && `(${buildLabel(pickedBuild)})`,
                ]
                    .filter(Boolean)
                    .join(' ')}
                // The gate holds the submit open, so the button has to keep
                // reading as in flight while it is up.
                isPending={isPending || pending !== null}
                onConfirm={rebuild}
            >
                {/* Mounted only while a submit is waiting on it — AuthDialog
                    opens itself whenever identity is unconfirmed, so leaving it
                    mounted would raise the gate on anyone who merely opened the
                    confirmation. */}
                {pending !== null && (
                    <AuthDialog onCancel={() => setPending(null)} />
                )}
            </RebuildConfirmDialog>
        </Form>
    )
}

export default RebuildForm
