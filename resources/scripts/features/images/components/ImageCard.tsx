import {
    imageDefinitionQueries,
    imageDefinitionSchema,
    updateImageDefinition,
    useDeleteImageDefinitionMutation,
} from '@/features/images/definitions/api.ts'
import HardwareForm from '@/features/images/hardware/HardwareForm'
import { ostypeItems } from '@/features/images/ostypes'
import ImageVersionsSheet from '@/features/images/versions/ImageVersionsSheet'
import ProvisionerPicker from '@/features/provisioners/components/ProvisionerPicker.tsx'
import { formatBytes } from '@/features/servers/storage/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { ImageGroup, ImageSource, ImageVersion } from '@/types/image.ts'
import { ImageDefinition } from '@/types/image.ts'
import { handleFormErrors, hasFieldErrorsOutside } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconCpu } from '@tabler/icons-react'
import { format } from 'date-fns'
import { useEffect, useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Badge, Tag } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { Form, FormButton } from '@/components/ui/Form'
import {
    CheckboxForm,
    GroupHeader,
    InputForm,
    SelectForm,
    TextareaForm,
} from '@/components/ui/Forms'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'

interface Props {
    imageGroup: ImageGroup
    image: ImageDefinition
}

/**
 * A catalog publishes no version, only when it built the image, so that date
 * is the label. The panel's own build count means nothing outside this panel.
 * An image imported before the date was stored has no label at all.
 */
const versionLabel = (version: ImageVersion) => {
    if (version.source !== ImageSource.REGISTRY) return version.version

    if (!version.builtAt) return null

    const date = format(new Date(version.builtAt), 'PP')

    return t`Built ${date}`
}

const ImageCard = ({ imageGroup, image }: Props) => {
    const { name } = image
    const [isEditing, setIsEditing] = useState(false)
    const [isDeleting, setIsDeleting] = useState(false)
    const [showingVersions, setShowingVersions] = useState(false)
    const mutate = useQueryMutator<ImageDefinition[]>(
        imageDefinitionQueries.list(imageGroup.uuid, {}).queryKey
    )

    const deleteImageMutation = useDeleteImageDefinitionMutation(
        imageGroup.uuid
    )

    const form = useForm<z.input<typeof imageDefinitionSchema>>({
        resolver: zodResolver(imageDefinitionSchema),
    })

    // The hardware form's defaults depend on it, so it is watched rather than
    // read once: switching to Windows has to change what "inherited" means.
    const ostype = form.watch('ostype') ?? image.ostype

    useEffect(() => {
        form.reset({
            name: image.name,
            description: image.description ?? '',
            ostype: image.ostype,
            hardware: image.hardware ?? {},
            sortOrder: image.sortOrder,
            isAdminOnly: image.isAdminOnly,
            provisionerUuids: image.provisionerUuids,
        })
    }, [image])

    const save = async (data: z.input<typeof imageDefinitionSchema>) => {
        try {
            const values = data as z.infer<typeof imageDefinitionSchema>
            const updatedImageDefinition = await updateImageDefinition(
                imageGroup.uuid,
                image.uuid,
                // Provisioners cannot run on Windows, so switching an image
                // to it takes them off rather than failing the save on a
                // field the form no longer shows.
                values.ostype.startsWith('win')
                    ? { ...values, provisionerUuids: [] }
                    : values
            )

            // The refetch runs in the background. The response is the row
            // already, so the form closes without waiting for it.
            void mutate(data => {
                if (!data) return data

                return data.map(item =>
                    item.uuid === updatedImageDefinition.uuid
                        ? updatedImageDefinition
                        : item
                )
            })

            setIsEditing(false)
            toast.add({ title: t`Image updated`, type: 'success' })
        } catch (e) {
            // The admin-only checkbox has no error line, so a refusal there
            // needs the toast.
            const shown = [
                'name',
                'description',
                'ostype',
                'hardware',
                'sort_order',
                ...(ostype.startsWith('win') ? [] : ['provisioner_uuids']),
            ]

            if (
                !handleFormErrors(e, form.setError) ||
                hasFieldErrorsOutside(e, shown)
            ) {
                toast.add({
                    title: t`Couldn’t save the image.`,
                    type: 'error',
                })
            }
        }
    }

    const del = async () => {
        try {
            await deleteImageMutation.trigger(image.uuid)
            setIsDeleting(false)
        } catch {
            // The mutation hook reports the failure.
        }
    }

    if (isEditing) {
        return (
            <Form {...form}>
                <form
                    noValidate
                    className={'flex flex-col gap-4 p-4'}
                    onSubmit={form.handleSubmit(save)}
                >
                    <InputForm name={'name'} label={t`Name`} />
                    <TextareaForm
                        name={'description'}
                        label={t`Description`}
                        description={t`Customers see this.`}
                    />
                    <SelectForm
                        name={'ostype'}
                        label={t`Operating system`}
                        description={t`Must match the guest.`}
                        items={ostypeItems()}
                    />
                    <div>
                        <GroupHeader
                            icon={<IconCpu className={'size-4'} />}
                            title={t`Hardware`}
                        />
                        <HardwareForm ostype={ostype} />
                    </div>
                    <InputForm
                        name={'sortOrder'}
                        label={t`Sort order`}
                        type={'number'}
                        min={0}
                        description={t`Lower first. Ties sort by name.`}
                    />
                    {/* The runner is a POSIX shell script that cloud-init
                        starts, so the panel refuses them on Windows. The
                        field stays, disabled, so the option doesn't vanish
                        without a word when the OS changes. */}
                    <ProvisionerPicker
                        name={'provisionerUuids'}
                        unavailableReason={
                            ostype.startsWith('win')
                                ? t`Provisioners run on Linux images only.`
                                : undefined
                        }
                    />
                    <CheckboxForm
                        name={'isAdminOnly'}
                        label={t`Admin only`}
                        description={t`Hidden from customers.`}
                    />

                    <div className={'flex justify-end gap-2'}>
                        <Button
                            variant={'ghost'}
                            onClick={() => {
                                setIsEditing(false)
                                form.reset()
                            }}
                            type={'button'}
                        >
                            <Trans>Cancel</Trans>
                        </Button>
                        <FormButton>
                            <Trans>Save changes</Trans>
                        </FormButton>
                    </div>
                </form>
            </Form>
        )
    }

    // Confirmed in the row rather than in a dialog over the sheet.
    if (isDeleting) {
        return (
            <div
                className={
                    'flex min-h-14 flex-wrap items-center gap-3 py-2 pr-2 pl-4'
                }
            >
                <p className={'min-w-0 flex-1'}>
                    <span className={'text-foreground font-medium'}>
                        <Trans>
                            Delete <bdi>{name}</bdi>?
                        </Trans>
                    </span>{' '}
                    <span className={'text-muted-foreground'}>
                        <Trans>Its versions go with it.</Trans>
                    </span>
                </p>
                <div className={'flex gap-2'}>
                    <Button
                        size={'sm'}
                        variant={'ghost'}
                        onClick={() => setIsDeleting(false)}
                        disabled={deleteImageMutation.isMutating}
                    >
                        <Trans>Cancel</Trans>
                    </Button>
                    <Button
                        size={'sm'}
                        variant={'destructive'}
                        onClick={del}
                        loading={deleteImageMutation.isMutating}
                    >
                        <Trans>Delete image</Trans>
                    </Button>
                </div>
            </div>
        )
    }

    const version = image.latestVersion && versionLabel(image.latestVersion)
    const details = [
        image.latestVersion && formatBytes(image.latestVersion.size),
        image.description,
    ]
        .filter(Boolean)
        .join(' · ')

    return (
        <div className={'flex min-h-14 items-center gap-3 py-2 pr-4 pl-4'}>
            <ImageVersionsSheet
                imageGroup={imageGroup}
                image={image}
                open={showingVersions}
                onOpenChange={setShowingVersions}
            />
            <div className={'flex min-w-0 grow flex-col'}>
                <span className={'flex min-w-0 items-center gap-1.5'}>
                    <button
                        type={'button'}
                        className={
                            'text-foreground truncate text-left font-medium underline-offset-4 hover:underline'
                        }
                        onClick={() => setShowingVersions(true)}
                    >
                        <bdi>{image.name}</bdi>
                    </button>
                    {version && <Tag className={'tabular-nums'}>{version}</Tag>}
                    {!image.latestVersion && (
                        // Nothing to install until a version is published.
                        <Badge variant={'warning'}>
                            <Trans>No version</Trans>
                        </Badge>
                    )}
                    {image.provisionerUuids.length > 0 && (
                        <Tag>
                            {plural(
                                { count: image.provisionerUuids.length },
                                {
                                    one: '# provisioner',
                                    other: '# provisioners',
                                }
                            )}
                        </Tag>
                    )}
                    {image.isAdminOnly && (
                        <Tag>
                            <Trans>Admin only</Trans>
                        </Tag>
                    )}
                </span>
                {details && (
                    <span
                        className={'text-hint text-muted-foreground truncate'}
                    >
                        {details}
                    </span>
                )}
            </div>
            <Actions name={image.name} permission={'image-groups.manage'}>
                <DropdownMenuItem onClick={() => setShowingVersions(true)}>
                    <Trans>Versions</Trans>
                </DropdownMenuItem>
                <DropdownMenuItem onClick={() => setIsEditing(true)}>
                    <Trans>Edit</Trans>
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    variant={'destructive'}
                    onClick={() => setIsDeleting(true)}
                >
                    <Trans>Delete</Trans>
                </DropdownMenuItem>
            </Actions>
        </div>
    )
}

export default ImageCard
