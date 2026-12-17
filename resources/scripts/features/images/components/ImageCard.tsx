import {
    imageDefinitionQueries,
    imageDefinitionSchema,
    updateImageDefinition,
    useDeleteImageDefinitionMutation,
} from '@/features/images/definitions/api.ts'
import HardwareForm from '@/features/images/hardware/HardwareForm'
import { OSTYPE_ITEMS } from '@/features/images/ostypes'
import ImageVersionsSheet from '@/features/images/versions/ImageVersionsSheet'
import ProvisionerPicker from '@/features/provisioners/components/ProvisionerPicker.tsx'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { ImageGroup, ImageSource, ImageVersion } from '@/types/image.ts'
import { ImageDefinition } from '@/types/image.ts'
import { handleFormErrors, hasFieldErrorsOutside } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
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
 * A catalogue publishes no version, only when it built the image, so that date
 * is the label. The panel's own build count means nothing outside this panel.
 * An image imported before the date was stored has no label at all.
 */
const versionLabel = (version: ImageVersion) => {
    if (version.source !== ImageSource.REGISTRY) return version.version

    return version.builtAt
        ? `Built ${format(new Date(version.builtAt), 'd MMM yyyy')}`
        : null
}

const ImageCard = ({ imageGroup, image }: Props) => {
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
            minimumCores: image.minimumCores ?? '',
            minimumMemory: image.minimumMemory ?? '',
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

                return data.map(t =>
                    t.uuid === updatedImageDefinition.uuid
                        ? updatedImageDefinition
                        : t
                )
            })

            setIsEditing(false)
            toast.add({ title: 'Image updated', type: 'success' })
        } catch (e) {
            // The admin-only checkbox has no error line, so a refusal there
            // needs the toast.
            const shown = [
                'name',
                'description',
                'ostype',
                'hardware',
                'minimum_cores',
                'minimum_memory',
                'sort_order',
                ...(ostype.startsWith('win') ? [] : ['provisioner_uuids']),
            ]

            if (
                !handleFormErrors(e, form.setError) ||
                hasFieldErrorsOutside(e, shown)
            ) {
                toast.add({
                    title: 'Couldn’t save the image.',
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
                    className={'flex flex-col gap-4 p-4'}
                    onSubmit={form.handleSubmit(save)}
                >
                    <InputForm name={'name'} label={'Name'} />
                    <TextareaForm
                        name={'description'}
                        label={'Description'}
                        description={'Customers see this.'}
                    />
                    <SelectForm
                        name={'ostype'}
                        label={'Operating system'}
                        description={'Must match the guest.'}
                        items={OSTYPE_ITEMS}
                    />
                    <div>
                        <GroupHeader
                            icon={<IconCpu className={'size-4'} />}
                            title={'Hardware'}
                        />
                        <HardwareForm ostype={ostype} />
                    </div>
                    <div className={'grid items-start gap-3 sm:grid-cols-3'}>
                        <InputForm
                            name={'minimumCores'}
                            label={'Minimum vCPUs'}
                            type={'number'}
                            min={1}
                            placeholder={'None'}
                        />
                        <InputForm
                            name={'minimumMemory'}
                            label={'Minimum memory'}
                            type={'number'}
                            min={1}
                            suffix={'MiB'}
                            placeholder={'None'}
                        />
                        <InputForm
                            name={'sortOrder'}
                            label={'Sort order'}
                            type={'number'}
                            min={0}
                        />
                    </div>
                    <p className={'text-muted-foreground -mt-2 text-sm'}>
                        The create form flags a server below the minimums. Lower
                        sort orders come first; ties sort by name.
                    </p>
                    {/* The runner is a POSIX shell script that cloud-init
                        starts, so the panel refuses them on Windows. */}
                    {!ostype.startsWith('win') && (
                        <ProvisionerPicker name={'provisionerUuids'} />
                    )}
                    <CheckboxForm
                        name={'isAdminOnly'}
                        label={'Admin only'}
                        description={'Hidden from customers.'}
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
                            Cancel
                        </Button>
                        <FormButton>Save changes</FormButton>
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
                        Delete {image.name}?
                    </span>{' '}
                    <span className={'text-muted-foreground'}>
                        Its versions go with it.
                    </span>
                </p>
                <div className={'flex gap-2'}>
                    <Button
                        size={'sm'}
                        variant={'ghost'}
                        onClick={() => setIsDeleting(false)}
                        disabled={deleteImageMutation.isMutating}
                    >
                        Cancel
                    </Button>
                    <Button
                        size={'sm'}
                        variant={'destructive'}
                        onClick={del}
                        loading={deleteImageMutation.isMutating}
                    >
                        Delete image
                    </Button>
                </div>
            </div>
        )
    }

    const version = image.latestVersion && versionLabel(image.latestVersion)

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
                        {image.name}
                    </button>
                    {version && <Tag className={'tabular-nums'}>{version}</Tag>}
                    {!image.latestVersion && (
                        // Nothing to install until a version is published.
                        <Badge variant={'warning'}>No version</Badge>
                    )}
                    {image.isAdminOnly && <Tag>Admin only</Tag>}
                </span>
                {image.description && (
                    <span
                        className={'text-hint text-muted-foreground truncate'}
                    >
                        {image.description}
                    </span>
                )}
            </div>
            <Actions>
                <DropdownMenuItem onClick={() => setShowingVersions(true)}>
                    Versions
                </DropdownMenuItem>
                <DropdownMenuItem onClick={() => setIsEditing(true)}>
                    Edit
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    variant={'destructive'}
                    onClick={() => setIsDeleting(true)}
                >
                    Delete
                </DropdownMenuItem>
            </Actions>
        </div>
    )
}

export default ImageCard
