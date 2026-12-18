import { imageDefinitionQueries } from '@/features/images/definitions/api.ts'
import DiskUploadField from '@/features/images/uploads/DiskUploadField'
import { UploadedDisk } from '@/features/images/uploads/api'
import {
    createImageVersion,
    deleteImageVersion,
    imageVersionSchema,
    setImageVersionActive,
    useImageVersions,
} from '@/features/images/versions/api'
import { formatBytes } from '@/features/servers/storage/api.ts'
import {
    ImageDefinition,
    ImageDiskRole,
    ImageGroup,
    ImageSource,
    ImageVersion,
} from '@/types/image.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { IconCloudUpload, IconPlus } from '@tabler/icons-react'
import { useQueryClient } from '@tanstack/react-query'
import { format } from 'date-fns'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { Form, FormButton } from '@/components/ui/Form'
import { CheckboxForm, InputForm } from '@/components/ui/Forms'
import { Input } from '@/components/ui/Input'
import {
    InputGroup,
    InputGroupAddon,
    InputGroupInput,
    InputGroupText,
} from '@/components/ui/InputGroup'
import { Label } from '@/components/ui/Label'
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/Sheet'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'

interface Props {
    imageGroup: ImageGroup
    image: ImageDefinition
    open: boolean
    onOpenChange: (open: boolean) => void
}

type DiskDraft = {
    slot: string
    role: ImageDiskRole
    url: string | null
    path: string | null
    sha256: string
    size: number
    virtualSize: number
    format: string
}

const emptySystemDisk = (): DiskDraft => ({
    slot: 'scsi0',
    role: ImageDiskRole.SYSTEM,
    url: null,
    path: null,
    sha256: '',
    size: 0,
    virtualSize: 0,
    format: 'qcow2',
})

/**
 * Publishes builds of an image, and retires old ones. Opened from a row in the
 * image group's sheet, it stacks on top of that sheet as a nested one.
 *
 * A version is never edited. Its disks are what a server was built from, so
 * changing them would rewrite the answer to "where did this machine come from"
 * for every server already pointing at it — a corrected build is a new version,
 * and an obsolete one is retired rather than deleted.
 */
const ImageVersionsSheet = ({
    imageGroup,
    image,
    open,
    onOpenChange,
}: Props) => {
    const queryClient = useQueryClient()
    const { data: versions } = useImageVersions(imageGroup.uuid, image.uuid)
    const [disks, setDisks] = useState<DiskDraft[]>([emptySystemDisk()])

    const form = useForm<z.input<typeof imageVersionSchema>>({
        resolver: zodResolver(imageVersionSchema),
        defaultValues: { version: '', isActive: true, disks: [] },
    })

    // The group's image list carries each image's current version, so it is
    // refreshed with the versions (whose key sits under it).
    const refresh = () =>
        queryClient.invalidateQueries({
            queryKey: imageDefinitionQueries.all(imageGroup.uuid),
        })

    const patch = (index: number, values: Partial<DiskDraft>) =>
        setDisks(current =>
            current.map((disk, i) =>
                i === index ? { ...disk, ...values } : disk
            )
        )

    /**
     * An upload answers three questions at once — the hash, the transfer size
     * and the provisioned size — none of which anyone should be typing.
     */
    const adopt = (index: number, uploaded: UploadedDisk) =>
        patch(index, {
            url: null,
            path: uploaded.path,
            sha256: uploaded.sha256,
            size: uploaded.size,
            virtualSize: uploaded.virtualSize,
            format: uploaded.format,
        })

    const submit = async (data: z.input<typeof imageVersionSchema>) => {
        try {
            await createImageVersion(imageGroup.uuid, image.uuid, {
                ...(data as z.infer<typeof imageVersionSchema>),
                disks: disks as any,
            })

            await refresh()
            form.reset()
            setDisks([emptySystemDisk()])
            toast.add({ title: 'Version published', type: 'success' })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: 'Couldn’t publish the version.',
                    type: 'error',
                })
            }
        }
    }

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                className={'flex w-11/12 flex-col overflow-y-auto sm:max-w-xl'}
                side={'right'}
            >
                <SheetHeader>
                    <SheetTitle className={'truncate'}>
                        <bdi>{image.name}</bdi> versions
                    </SheetTitle>
                    <SheetDescription className={'sr-only'}>
                        Versions of <bdi>{image.name}</bdi>
                    </SheetDescription>
                </SheetHeader>
                <Form {...form}>
                    <form
                        className={'flex grow flex-col gap-5'}
                        onSubmit={form.handleSubmit(submit)}
                    >
                        <Card>
                            <CardContent variant={'rows'}>
                                {versions?.length === 0 && (
                                    <CardRow
                                        className={'text-muted-foreground'}
                                    >
                                        No versions
                                    </CardRow>
                                )}
                                {versions?.map(version => (
                                    <VersionRow
                                        key={version.uuid}
                                        version={version}
                                        onToggle={async () => {
                                            try {
                                                await setImageVersionActive(
                                                    imageGroup.uuid,
                                                    image.uuid,
                                                    version.uuid,
                                                    !version.isActive
                                                )
                                                await refresh()
                                            } catch {
                                                toast.add({
                                                    title: version.isActive
                                                        ? 'Couldn’t retire the version.'
                                                        : 'Couldn’t restore the version.',
                                                    type: 'error',
                                                })
                                            }
                                        }}
                                        onDelete={async () => {
                                            try {
                                                await deleteImageVersion(
                                                    imageGroup.uuid,
                                                    image.uuid,
                                                    version.uuid
                                                )
                                                await refresh()
                                            } catch {
                                                toast.add({
                                                    title: 'Servers were built from this version. Retire it instead.',
                                                    type: 'error',
                                                })
                                            }
                                        }}
                                    />
                                ))}
                            </CardContent>
                        </Card>

                        <div className={'flex flex-col gap-4'}>
                            <p
                                className={
                                    'text-foreground text-sm font-medium'
                                }
                            >
                                New version
                            </p>
                            <InputForm
                                name={'version'}
                                label={'Version'}
                                placeholder={'1.0.0'}
                            />
                            <CheckboxForm
                                name={'isActive'}
                                label={'Use for new servers'}
                                description={
                                    'New servers and reinstalls get the highest version that isn’t retired. Leave this off to publish it retired.'
                                }
                            />

                            {disks.map((disk, index) => (
                                <DiskRow
                                    key={index}
                                    disk={disk}
                                    onChange={values => patch(index, values)}
                                    onUploaded={uploaded =>
                                        adopt(index, uploaded)
                                    }
                                    onRemove={
                                        disk.role === ImageDiskRole.SYSTEM
                                            ? undefined
                                            : () =>
                                                  setDisks(current =>
                                                      current.filter(
                                                          (_, i) => i !== index
                                                      )
                                                  )
                                    }
                                />
                            ))}

                            {!disks.some(
                                d => d.role === ImageDiskRole.EFIVARS
                            ) && (
                                <Button
                                    type={'button'}
                                    variant={'outline'}
                                    size={'sm'}
                                    className={'self-start'}
                                    onClick={() =>
                                        setDisks(current => [
                                            ...current,
                                            {
                                                ...emptySystemDisk(),
                                                slot: 'efidisk0',
                                                role: ImageDiskRole.EFIVARS,
                                            },
                                        ])
                                    }
                                >
                                    <IconPlus className={'size-4'} />
                                    Add UEFI varstore
                                </Button>
                            )}
                        </div>
                        <SheetFooter className={'mt-auto'}>
                            <FormButton>Publish version</FormButton>
                        </SheetFooter>
                    </form>
                </Form>
            </SheetContent>
        </Sheet>
    )
}

const VersionRow = ({
    version,
    onToggle,
    onDelete,
}: {
    version: ImageVersion
    onToggle: () => Promise<void>
    onDelete: () => Promise<void>
}) => {
    const [confirming, setConfirming] = useState(false)
    const [busy, setBusy] = useState(false)

    // A catalogue publishes no version, only when it built the image, so a
    // catalogue build is named by that date. The panel's own build count
    // means nothing outside this panel.
    const builtOn =
        version.source === ImageSource.REGISTRY && version.builtAt
            ? format(new Date(version.builtAt), 'd MMM yyyy')
            : null
    const label =
        version.source !== ImageSource.REGISTRY
            ? version.version
            : builtOn
              ? `Built ${builtOn}`
              : 'Undated build'

    if (confirming) {
        return (
            <div
                className={
                    'flex min-h-12 flex-wrap items-center gap-3 py-2 pr-2 pl-4'
                }
            >
                <p className={'text-foreground min-w-0 flex-1 font-medium'}>
                    {builtOn
                        ? `Delete the build from ${builtOn}?`
                        : `Delete ${label}?`}
                </p>
                <div className={'flex gap-2'}>
                    <Button
                        type={'button'}
                        size={'sm'}
                        variant={'ghost'}
                        disabled={busy}
                        onClick={() => setConfirming(false)}
                    >
                        Cancel
                    </Button>
                    <Button
                        type={'button'}
                        size={'sm'}
                        variant={'destructive'}
                        loading={busy}
                        onClick={async () => {
                            setBusy(true)
                            await onDelete()
                            setBusy(false)
                            setConfirming(false)
                        }}
                    >
                        Delete version
                    </Button>
                </div>
            </div>
        )
    }

    return (
        <div className={'flex min-h-12 items-center gap-3 py-2 pr-4 pl-4'}>
            <div className={'flex min-w-0 grow flex-col'}>
                <span className={'flex items-center gap-1.5'}>
                    <span className={'text-foreground font-medium'}>
                        {label}
                    </span>
                    {!version.isActive && (
                        <Badge variant={'neutral'}>Retired</Badge>
                    )}
                </span>
                <span
                    className={
                        'text-hint text-muted-foreground truncate tabular-nums'
                    }
                >
                    {[
                        `${formatBytes(version.size)} to transfer`,
                        `${formatBytes(version.minimumDisk)} provisioned`,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </span>
            </div>
            <Actions>
                <DropdownMenuItem onClick={() => void onToggle()}>
                    {version.isActive ? 'Retire' : 'Restore'}
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    variant={'destructive'}
                    onClick={() => setConfirming(true)}
                >
                    Delete
                </DropdownMenuItem>
            </Actions>
        </div>
    )
}

const DiskRow = ({
    disk,
    onChange,
    onUploaded,
    onRemove,
}: {
    disk: DiskDraft
    onChange: (values: Partial<DiskDraft>) => void
    onUploaded: (uploaded: UploadedDisk) => void
    onRemove?: () => void
}) => (
    <Card>
        <CardHeader>
            <CardTitle>
                {disk.role === ImageDiskRole.SYSTEM
                    ? 'System disk'
                    : 'UEFI varstore'}{' '}
                <span className={'text-muted-foreground font-normal'}>
                    {disk.slot}
                </span>
            </CardTitle>
            {onRemove && (
                <CardAction>
                    <Button
                        type={'button'}
                        variant={'ghost'}
                        onClick={onRemove}
                    >
                        Remove
                    </Button>
                </CardAction>
            )}
        </CardHeader>
        <CardContent className={'flex flex-col gap-4'}>
            {disk.path ? (
                <p className={'text-muted-foreground flex items-center gap-2'}>
                    <IconCloudUpload className={'size-4 shrink-0'} />
                    Hosted by Convoy · {formatBytes(disk.size)} ·{' '}
                    {formatBytes(disk.virtualSize)} provisioned
                </p>
            ) : (
                <>
                    <div className={'flex flex-col gap-2'}>
                        <Label>Link</Label>
                        <Input
                            placeholder={'https://example.com/image.qcow2'}
                            value={disk.url ?? ''}
                            onChange={event =>
                                onChange({
                                    url: event.target.value || null,
                                    path: null,
                                })
                            }
                        />
                    </div>
                    <div className={'flex flex-col gap-2'}>
                        <Label>Or upload a file</Label>
                        <DiskUploadField onUploaded={onUploaded} />
                    </div>
                </>
            )}

            {/* Only needed for a link: an upload is hashed and measured on arrival. */}
            {!disk.path && (
                <div className={'grid gap-3 sm:grid-cols-[1.4fr_1fr_1fr]'}>
                    <div className={'flex min-w-0 flex-col gap-2'}>
                        <Label>SHA-256</Label>
                        <Input
                            value={disk.sha256}
                            onChange={event =>
                                onChange({ sha256: event.target.value.trim() })
                            }
                        />
                    </div>
                    <ByteField
                        label={'File size'}
                        value={disk.size}
                        onChange={size => onChange({ size })}
                    />
                    <ByteField
                        label={'Provisioned size'}
                        value={disk.virtualSize}
                        onChange={virtualSize => onChange({ virtualSize })}
                    />
                </div>
            )}
        </CardContent>
    </Card>
)

const ByteField = ({
    label,
    value,
    onChange,
}: {
    label: string
    value: number
    onChange: (value: number) => void
}) => (
    <div className={'flex min-w-0 flex-col gap-2'}>
        <Label>{label}</Label>
        <InputGroup>
            <InputGroupInput
                inputMode={'numeric'}
                value={value || ''}
                onChange={event => onChange(Number(event.target.value))}
            />
            <InputGroupAddon align={'inline-end'}>
                <InputGroupText>bytes</InputGroupText>
            </InputGroupAddon>
        </InputGroup>
    </div>
)

export default ImageVersionsSheet
