import ImageMark from '@/features/images/components/ImageMark.tsx'
import {
    type ImageCatalogEntry,
    useImageCatalog,
} from '@/features/images/use-image-catalog.ts'
import type { ImageDefinition } from '@/types/image.ts'
import { cn } from '@/utils'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCheck, IconUser } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'
import { KeyboardEvent, useMemo, useRef, useState } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { useHoldDialogDismiss } from '@/components/ui/Dialog/dismissal.ts'
import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import {
    Popover,
    PopoverBody,
    PopoverContent,
    PopoverFooter,
    PopoverSearch,
    PopoverTrigger,
    popoverItemClassName,
} from '@/components/ui/Popover'

import { imageNeeds } from '../form'
import PickerTrigger from './PickerTrigger'

const matches = (text: string | null | undefined, query: string) =>
    !!text && text.toLowerCase().includes(query)

/** Up and down move between the rows of one pane. */
const moveFocus = (event: KeyboardEvent<HTMLDivElement>) => {
    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return

    const rows = Array.from(
        event.currentTarget.querySelectorAll<HTMLButtonElement>(
            'button:not([aria-disabled=true])'
        )
    )
    const at = rows.indexOf(document.activeElement as HTMLButtonElement)
    const next = rows[at + (event.key === 'ArrowDown' ? 1 : -1)]

    if (next) {
        event.preventDefault()
        next.focus()
    }
}

const OwnerMark = ({ size }: { size: 'sm' | 'md' }) => (
    <span
        aria-hidden
        className={cn(
            'bg-hover text-muted-foreground grid shrink-0 place-items-center',
            size === 'md'
                ? 'rounded-control size-8 [&_svg]:size-[18px]'
                : 'rounded-tile size-5 [&_svg]:size-3'
        )}
    >
        <IconUser stroke={1.75} />
    </span>
)

/**
 * The image a server is built from (Pickers board, "Image"): groups on the
 * left with how many images each holds, the group's images on the right, one
 * search over both. A group of one is picked in one click. An image the size
 * in the form can't run stays listed, grayed, with what it needs. Below the
 * lists, the choice can be left to the server's owner.
 */
const ImagePicker = () => {
    const { t } = useLingui()
    const { setValue, clearErrors } = useFormContext()
    const [imageGroupId, imageUuid, disk, isOwnersChoice] = useWatch({
        name: ['imageGroupId', 'imageUuid', 'disk', 'deferredOsSelection'],
    })
    const size = { disk }
    const { entries, isLoading, isDeleted } = useImageCatalog()
    const [open, setOpen] = useState(false)
    const [query, setQuery] = useState('')
    const [activeUuid, setActiveUuid] = useState<string | null>(null)
    const searchRef = useRef<HTMLInputElement>(null)

    useHoldDialogDismiss(open)

    const selectedEntry = isOwnersChoice
        ? undefined
        : entries.find(entry =>
              entry.images.some(image => image.uuid === imageUuid)
          )
    const selected = selectedEntry?.images.find(
        image => image.uuid === imageUuid
    )
    const selectedNeeds = selected ? imageNeeds(selected, size) : null

    const search = query.trim().toLowerCase()

    // A group stays when its own name matches (all its images then show) or
    // when any of its images does (only those show).
    const visible = useMemo(
        () =>
            entries
                .map(entry => ({
                    ...entry,
                    images:
                        !search || matches(entry.group.name, search)
                            ? entry.images
                            : entry.images.filter(
                                  image =>
                                      matches(image.name, search) ||
                                      matches(image.description, search)
                              ),
                }))
                .filter(
                    entry =>
                        entry.images.length > 0 ||
                        (!search && !isLoading) ||
                        matches(entry.group.name, search)
                ),
        [entries, search, isLoading]
    )

    const active =
        visible.find(entry => entry.group.uuid === activeUuid) ?? visible[0]

    const pick = (entry: ImageCatalogEntry, image: ImageDefinition) => {
        setValue('imageGroupId', entry.group.uuid, { shouldDirty: true })
        setValue('imageUuid', image.uuid, { shouldDirty: true })
        setValue('deferredOsSelection', false, { shouldDirty: true })
        clearErrors('imageUuid')
        setOpen(false)
    }

    const leaveToOwner = () => {
        setValue('deferredOsSelection', true, { shouldDirty: true })
        clearErrors(['imageUuid', 'accountPassword', 'sshKey'])
        setOpen(false)
    }

    const pickGroup = (entry: ImageCatalogEntry) => {
        const [only] = entry.images

        // One image: nothing to choose between, so the group is the pick.
        if (entry.images.length === 1 && only && !imageNeeds(only, size)) {
            pick(entry, only)

            return
        }

        setActiveUuid(entry.group.uuid)
    }

    const groupsRef = useRef<HTMLDivElement>(null)
    const imagesRef = useRef<HTMLDivElement>(null)

    /** Enter takes the only match; otherwise it moves into the list, as the arrow does. */
    const onSearchKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.nativeEvent.isComposing) return
        if (event.key !== 'Enter' && event.key !== 'ArrowDown') return

        event.preventDefault()

        const fitting = visible.flatMap(entry =>
            entry.images
                .filter(image => !imageNeeds(image, size))
                .map(image => ({ entry, image }))
        )

        if (event.key === 'Enter' && search && fitting.length === 1) {
            pick(fitting[0]!.entry, fitting[0]!.image)

            return
        }

        // With one group left there is nothing to choose on the left.
        const pane = visible.length === 1 ? imagesRef : groupsRef
        const row =
            pane.current?.querySelector<HTMLButtonElement>(
                'button[aria-selected=true]:not([aria-disabled=true])'
            ) ??
            pane.current?.querySelector<HTMLButtonElement>(
                'button:not([aria-disabled=true])'
            )

        row?.focus()
    }

    return (
        <FormField
            name={'imageUuid'}
            render={({ field, fieldState }) => (
                <FormItem>
                    <FormLabel>
                        <Trans>Image</Trans>
                    </FormLabel>
                    <Popover
                        open={open}
                        onOpenChange={next => {
                            setOpen(next)
                            if (next) {
                                setActiveUuid(
                                    selectedEntry?.group.uuid ??
                                        imageGroupId ??
                                        null
                                )
                            } else {
                                setQuery('')
                            }
                        }}
                    >
                        <FormControl>
                            <PopoverTrigger
                                render={
                                    <PickerTrigger
                                        ref={field.ref}
                                        aria-invalid={
                                            !!fieldState.error ||
                                            !!selectedNeeds
                                        }
                                        mark={
                                            selectedEntry ? (
                                                <ImageMark
                                                    icon={
                                                        selectedEntry.group.icon
                                                    }
                                                    name={
                                                        selectedEntry.group.name
                                                    }
                                                />
                                            ) : isOwnersChoice ? (
                                                <OwnerMark size={'md'} />
                                            ) : undefined
                                        }
                                        title={
                                            isOwnersChoice
                                                ? t`Owner chooses`
                                                : selected?.name
                                        }
                                        placeholder={t`Select an image`}
                                        // Always the two-line trigger, empty
                                        // or picked, so it keeps its height.
                                        summary={
                                            isOwnersChoice
                                                ? t`Installed once they pick an image`
                                                : (selected?.description ?? '')
                                        }
                                    />
                                }
                            />
                        </FormControl>
                        <PopoverContent
                            align={'start'}
                            // On a touch screen that would open the keyboard
                            // over the list; the other pickers don't either.
                            initialFocus={type =>
                                type === 'touch' || searchRef.current
                            }
                            className={
                                'w-(--anchor-width) min-w-[min(28rem,calc(100vw-2rem))]'
                            }
                        >
                            <PopoverSearch
                                ref={searchRef}
                                value={query}
                                onChange={event => setQuery(event.target.value)}
                                onKeyDown={onSearchKeyDown}
                                placeholder={t`Search images`}
                                aria-label={t`Search images`}
                            />
                            <div
                                className={
                                    'grid h-[268px] grid-cols-[minmax(0,40%)_minmax(0,1fr)] sm:grid-cols-[minmax(0,188px)_minmax(0,1fr)]'
                                }
                            >
                                <PopoverBody
                                    ref={groupsRef}
                                    role={'listbox'}
                                    aria-label={t`Image groups`}
                                    onKeyDown={moveFocus}
                                    className={
                                        'shadow-[inset_-1px_0_0_var(--hairline)]'
                                    }
                                >
                                    {visible.map(entry => {
                                        const isActive =
                                            entry.group.uuid ===
                                            active?.group.uuid

                                        return (
                                            <button
                                                key={entry.group.uuid}
                                                type={'button'}
                                                role={'option'}
                                                aria-selected={isActive}
                                                data-selected={
                                                    isActive ? '' : undefined
                                                }
                                                onClick={() => pickGroup(entry)}
                                                onKeyDown={event => {
                                                    if (
                                                        event.key ===
                                                        'ArrowRight'
                                                    ) {
                                                        event.preventDefault()
                                                        setActiveUuid(
                                                            entry.group.uuid
                                                        )
                                                        ;(
                                                            event.currentTarget
                                                                .closest(
                                                                    '[data-slot=popover-body]'
                                                                )
                                                                ?.nextElementSibling?.querySelector(
                                                                    'button:not([aria-disabled=true])'
                                                                ) as HTMLButtonElement | null
                                                        )?.focus()
                                                    }
                                                }}
                                                className={cn(
                                                    popoverItemClassName,
                                                    'h-[34px] gap-2 py-0 pointer-coarse:h-11',
                                                    isActive
                                                        ? 'font-medium'
                                                        : 'text-muted-foreground'
                                                )}
                                            >
                                                <ImageMark
                                                    size={'sm'}
                                                    icon={entry.group.icon}
                                                    name={entry.group.name}
                                                />
                                                <span
                                                    className={
                                                        'min-w-0 flex-1 truncate'
                                                    }
                                                >
                                                    {entry.group.name}
                                                </span>
                                                <span
                                                    className={
                                                        'text-meta text-faint font-normal tabular-nums'
                                                    }
                                                >
                                                    {entry.images.length}
                                                </span>
                                            </button>
                                        )
                                    })}
                                    {!isLoading && visible.length === 0 && (
                                        <p
                                            className={
                                                'text-muted-foreground px-2 py-6 text-center'
                                            }
                                        >
                                            {entries.length > 0 ? (
                                                <Trans>No images found</Trans>
                                            ) : (
                                                <Link
                                                    to={'/admin/images'}
                                                    className={
                                                        'text-foreground underline underline-offset-4'
                                                    }
                                                >
                                                    <Trans>Add an image</Trans>
                                                </Link>
                                            )}
                                        </p>
                                    )}
                                </PopoverBody>
                                <PopoverBody
                                    ref={imagesRef}
                                    role={'listbox'}
                                    aria-label={active?.group.name ?? t`Images`}
                                    onKeyDown={event => {
                                        if (event.key === 'ArrowLeft') {
                                            ;(
                                                event.currentTarget.previousElementSibling?.querySelector(
                                                    'button[aria-selected=true]'
                                                ) as HTMLButtonElement | null
                                            )?.focus()
                                        }
                                        moveFocus(event)
                                    }}
                                >
                                    {active?.images.map(image => {
                                        const needs = imageNeeds(image, size)
                                        const isPicked =
                                            image.uuid === imageUuid

                                        return (
                                            <button
                                                key={image.uuid}
                                                type={'button'}
                                                role={'option'}
                                                aria-selected={isPicked}
                                                aria-disabled={!!needs}
                                                data-selected={
                                                    isPicked ? '' : undefined
                                                }
                                                onClick={() =>
                                                    !needs &&
                                                    pick(active, image)
                                                }
                                                className={cn(
                                                    popoverItemClassName,
                                                    'aria-disabled:hover:bg-transparent',
                                                    needs &&
                                                        'cursor-not-allowed'
                                                )}
                                            >
                                                <span
                                                    className={
                                                        'flex min-w-0 flex-1 flex-col'
                                                    }
                                                >
                                                    {/* What it needs goes beside the
                                                        name, or under it when both
                                                        don't fit. */}
                                                    <span
                                                        className={
                                                            'flex min-w-0 flex-wrap items-center gap-x-2 gap-y-0.5'
                                                        }
                                                    >
                                                        <span
                                                            className={cn(
                                                                'max-w-full truncate font-medium',
                                                                needs &&
                                                                    'text-faint'
                                                            )}
                                                        >
                                                            {image.name}
                                                        </span>
                                                        {needs && (
                                                            <span
                                                                className={
                                                                    'bg-hover text-muted-foreground inline-flex h-[18px] shrink-0 items-center rounded-[5px] px-1.5 text-xs whitespace-nowrap'
                                                                }
                                                            >
                                                                {needs}
                                                            </span>
                                                        )}
                                                    </span>
                                                    {image.description && (
                                                        <span
                                                            className={cn(
                                                                'text-hint truncate',
                                                                needs
                                                                    ? 'text-faint'
                                                                    : 'text-muted-foreground'
                                                            )}
                                                        >
                                                            {image.description}
                                                        </span>
                                                    )}
                                                </span>
                                                {isPicked && (
                                                    <IconCheck
                                                        aria-hidden
                                                        stroke={2.2}
                                                        className={
                                                            'size-[15px] shrink-0'
                                                        }
                                                    />
                                                )}
                                            </button>
                                        )
                                    })}
                                </PopoverBody>
                            </div>
                            <PopoverFooter className={'h-auto px-1 py-1'}>
                                <button
                                    type={'button'}
                                    aria-pressed={!!isOwnersChoice}
                                    data-selected={
                                        isOwnersChoice ? '' : undefined
                                    }
                                    onClick={leaveToOwner}
                                    className={cn(
                                        popoverItemClassName,
                                        'h-[34px] gap-2 py-0'
                                    )}
                                >
                                    <OwnerMark size={'sm'} />
                                    <Trans>Owner chooses</Trans>
                                </button>
                            </PopoverFooter>
                        </PopoverContent>
                    </Popover>
                    {fieldState.error ? (
                        <FormMessage />
                    ) : !isOwnersChoice && isDeleted(imageUuid) ? (
                        <p
                            role={'alert'}
                            className={'text-hint text-danger-text'}
                        >
                            <Trans>
                                The image chosen before was deleted. Choose
                                another one.
                            </Trans>
                        </p>
                    ) : (
                        selectedNeeds && (
                            <p
                                role={'alert'}
                                className={'text-hint text-danger-text'}
                            >
                                {selectedNeeds}
                            </p>
                        )
                    )}
                </FormItem>
            )}
        />
    )
}

export default ImagePicker
