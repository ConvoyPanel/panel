import {
    provisionerQueries,
    setProvisionerImages,
} from '@/features/provisioners/api.ts'
import type {
    Provisioner,
    ProvisionerImage,
} from '@/features/provisioners/types.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useMutation, useQuery } from '@tanstack/react-query'
import { useCallback, useEffect, useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import { Button } from '@/components/ui/Button'
import { Checkbox } from '@/components/ui/Checkbox'
import { DiscardGuard } from '@/components/ui/Dialog/dismissal.ts'
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

/** The same cap the image form has. */
const MAX_PER_IMAGE = 10

interface Props {
    provisioner: Provisioner | null
    close: () => void
}

/**
 * Why an image can't gain this provisioner, or null if it can. One that
 * already runs it can always lose it.
 */
const blockedReason = (image: ProvisionerImage): string | null => {
    if (image.attached) return null
    if (image.ostype.startsWith('win')) return t`Windows image`
    if (image.provisionerCount >= MAX_PER_IMAGE)
        return t`Runs ${MAX_PER_IMAGE} already`

    return null
}

/** The first message of a 422, for the toast. */
const firstError = (error: unknown): string | undefined => {
    const errors = (
        error as {
            response?: { data?: { errors?: Record<string, string[]> } }
        }
    )?.response?.data?.errors

    return errors ? Object.values(errors)[0]?.[0] : undefined
}

/** Which images run a provisioner, picked from the provisioner's side. */
const ProvisionerImagesDialog = ({ provisioner, close }: Props) => {
    const uuid = provisioner?.uuid ?? ''
    const name = provisioner?.name
    const {
        data: images,
        isLoading,
        isError,
        refetch,
    } = useQuery({
        ...provisionerQueries.images(uuid),
        enabled: provisioner !== null,
    })
    const [checked, setChecked] = useState<Set<string>>(new Set())

    const reset = useCallback(() => {
        if (images) {
            setChecked(new Set(images.filter(i => i.attached).map(i => i.uuid)))
        }
    }, [images])

    useEffect(reset, [reset])

    const isDirty =
        images?.some(image => image.attached !== checked.has(image.uuid)) ??
        false

    const save = useMutation({
        mutationFn: () => setProvisionerImages(uuid, [...checked]),
        onSuccess: async () => {
            toast.add({ title: t`Images updated`, type: 'success' })
            close()
            await Promise.all([
                queryClient.invalidateQueries({
                    queryKey: provisionerQueries.all(),
                }),
                queryClient.invalidateQueries({
                    queryKey: ['admin', 'image-groups'],
                }),
            ])
        },
        onError: error =>
            toast.add({
                title: firstError(error) ?? t`Couldn’t update the images.`,
                type: 'error',
            }),
    })

    const toggle = (imageUuid: string, on: boolean) =>
        setChecked(current => {
            const next = new Set(current)
            if (on) next.add(imageUuid)
            else next.delete(imageUuid)
            return next
        })

    // Grouped as the Images page groups them; the server sorts them already.
    const groups = Object.values(
        (images ?? []).reduce<
            Record<string, { name: string; images: ProvisionerImage[] }>
        >((acc, image) => {
            acc[image.imageGroupUuid] ??= {
                name: image.imageGroupName,
                images: [],
            }
            acc[image.imageGroupUuid].images.push(image)
            return acc
        }, {})
    )

    return (
        <ResponsiveDialog
            open={provisioner !== null}
            onOpenChange={open => !open && close()}
        >
            <ResponsiveDialogContent className={'sm:max-w-lg'}>
                <DiscardGuard isDirty={isDirty} reset={reset} />
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>
                            Images that run <bdi>{name}</bdi>
                        </Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            An image you add runs it after its other
                            provisioners. Change the order in the image’s
                            settings.
                        </Trans>
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                    {isError && !images ? (
                        <CollectionErrorState onRetry={refetch} />
                    ) : isLoading || !images ? (
                        <Skeleton className={'h-32 rounded-[12px]'} />
                    ) : images.length === 0 ? (
                        <p className={'text-muted-foreground'}>
                            <Trans>No images yet. Add one under Images.</Trans>
                        </p>
                    ) : (
                        groups.map(group => (
                            <fieldset
                                key={group.name}
                                className={'flex flex-col gap-1'}
                            >
                                <legend
                                    className={
                                        'text-muted-foreground mb-1 text-xs font-medium'
                                    }
                                >
                                    <bdi>{group.name}</bdi>
                                </legend>
                                {group.images.map(image => {
                                    const reason = blockedReason(image)

                                    return (
                                        <label
                                            key={image.uuid}
                                            className={
                                                'flex min-h-9 items-center gap-3'
                                            }
                                        >
                                            <Checkbox
                                                checked={checked.has(
                                                    image.uuid
                                                )}
                                                disabled={
                                                    reason !== null ||
                                                    save.isPending
                                                }
                                                onCheckedChange={on =>
                                                    toggle(image.uuid, on)
                                                }
                                            />
                                            <span
                                                className={
                                                    'text-foreground min-w-0 grow truncate'
                                                }
                                            >
                                                <bdi>{image.name}</bdi>
                                            </span>
                                            {reason && (
                                                <span
                                                    className={
                                                        'text-muted-foreground shrink-0 text-xs'
                                                    }
                                                >
                                                    {reason}
                                                </span>
                                            )}
                                        </label>
                                    )
                                })}
                            </fieldset>
                        ))
                    )}
                </ResponsiveDialogBody>
                <ResponsiveDialogFooter className={'mt-4'}>
                    <ResponsiveDialogClose
                        render={
                            <Button variant={'ghost'} type={'button'}>
                                <Trans>Cancel</Trans>
                            </Button>
                        }
                    />
                    <Button
                        onClick={() => save.mutate()}
                        loading={save.isPending}
                        disabled={!images}
                    >
                        <Trans>Save</Trans>
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default ProvisionerImagesDialog
