import { imageGroupQueries } from '@/features/images/api.ts'
import ImageGroupMark from '@/features/images/components/ImageGroupMark.tsx'
import {
    importRegistryTemplates,
    registryQueries,
    useRefreshRegistryCatalog,
    useRegistryCatalog,
} from '@/features/images/registry/api.ts'
import { formatBytes } from '@/features/servers/storage/api.ts'
import {
    ImageIcon,
    RegistryGroup,
    RegistryImportStatus,
    RegistryTemplate,
} from '@/types/image.ts'
import { IconCheck, IconRefresh } from '@tabler/icons-react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { format, isThisYear } from 'date-fns'
import { Fragment } from 'react'

import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/Sheet'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { StatusDot } from '@/components/ui/Status'
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/Table'
import { toast } from '@/components/ui/Toast'

interface Props {
    open: boolean
    onOpenChange: (open: boolean) => void
}

/**
 * The icon the panel would give a group of this name, so a catalogue row looks
 * like the image it becomes.
 */
const iconFor = (slug: string): ImageIcon | null => {
    const normalized = slug.replace(/-/g, '_')

    return (
        Object.values(ImageIcon).find(
            icon => normalized === icon || normalized.startsWith(icon)
        ) ?? (normalized.startsWith('windows') ? ImageIcon.WINDOWS : null)
    )
}

/** The year only when it is not this one, so the column stays narrow. */
const builtOn = (builtAt: string) => {
    const date = new Date(builtAt)

    return format(date, isThisYear(date) ? 'd MMM' : 'd MMM yyyy')
}

/** Newest release first: 10, 9, 8 rather than the catalogue's 10, 8, 9. */
const newestFirst = (templates: RegistryTemplate[]) =>
    [...templates].sort((a, b) =>
        b.display.localeCompare(a.display, undefined, { numeric: true })
    )

/**
 * Browses a published catalogue and copies entries into the panel.
 *
 * One table for the whole catalogue, its groups as divider rows. Importing
 * writes an ordinary image group, definition and version, which the operator
 * then owns outright.
 */
const ImageCatalogSheet = ({ open, onOpenChange }: Props) => {
    const queryClient = useQueryClient()
    const { data: catalog, isLoading, isError, refetch } = useRegistryCatalog()
    const { mutate: refresh, isPending: refreshing } =
        useRefreshRegistryCatalog()

    const { mutateAsync, isPending, variables } = useMutation({
        mutationFn: (template: RegistryTemplate) =>
            importRegistryTemplates([template.slug]),
        onSuccess: async (results, template) => {
            await Promise.all([
                queryClient.invalidateQueries({
                    queryKey: imageGroupQueries.lists(),
                }),
                queryClient.invalidateQueries({
                    queryKey: registryQueries.all(),
                }),
            ])

            const result = results[0]

            // Named by its build date: the catalogue publishes no version,
            // and the panel's own build count means nothing outside it.
            toast.add({
                title: !result?.created
                    ? 'This build is already here'
                    : template.builtAt
                      ? `Imported the build from ${format(new Date(template.builtAt), 'd MMM yyyy')}`
                      : `Imported ${template.display}`,
                type: 'success',
            })
        },
        onError: () => {
            toast.add({ title: 'Couldn’t import the image.', type: 'error' })
        },
    })

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                className={'flex w-11/12 flex-col overflow-y-auto sm:max-w-2xl'}
                side={'right'}
            >
                <SheetHeader className={'flex-row items-center gap-1.5'}>
                    <SheetTitle className={'min-w-0 grow truncate'}>
                        {catalog?.name ?? 'Image catalogue'}
                    </SheetTitle>
                    {/* Beside the close button and on its line: 28px on the
                        title's 24px, so it overhangs 2px each way. */}
                    <Button
                        variant={'ghost'}
                        size={'icon-sm'}
                        className={'text-faint -my-0.5'}
                        aria-label={'Refresh'}
                        icon={<IconRefresh />}
                        loading={refreshing}
                        onClick={() =>
                            refresh(undefined, {
                                onError: () =>
                                    toast.add({
                                        title: 'Couldn’t refresh the catalogue.',
                                        type: 'error',
                                    }),
                            })
                        }
                    />
                </SheetHeader>

                {isError ? (
                    <Card>
                        <CardContent>
                            <CollectionErrorState
                                onRetry={refetch}
                                title={'Couldn’t read the catalogue'}
                                description={
                                    'Check that the panel can reach it, then try again.'
                                }
                            />
                        </CardContent>
                    </Card>
                ) : isLoading ? (
                    <Skeleton className={'h-64 rounded-[12px]'} />
                ) : !catalog || catalog.groups.length === 0 ? (
                    <Card>
                        <CardContent>
                            <SimpleEmptyState
                                illustration={'disc'}
                                title={'No images in this catalogue'}
                            />
                        </CardContent>
                    </Card>
                ) : (
                    <Card>
                        <Table variant={'tray'}>
                            <caption className={'sr-only'}>
                                Images in this catalogue
                            </caption>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className={'w-full'}>
                                        Image
                                    </TableHead>
                                    <TableHead className={'max-sm:hidden'}>
                                        Built
                                    </TableHead>
                                    <TableHead
                                        className={'text-right max-sm:hidden'}
                                    >
                                        Download
                                    </TableHead>
                                    <TableHead
                                        className={'text-right max-sm:hidden'}
                                    >
                                        Disk
                                    </TableHead>
                                    <TableHead>
                                        <span className={'sr-only'}>
                                            Status
                                        </span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {catalog.groups.map((group: RegistryGroup) => (
                                    <Fragment key={group.slug}>
                                        <TableRow>
                                            <TableCell
                                                colSpan={5}
                                                className={
                                                    'bg-panel! text-hint h-9 py-0 font-medium'
                                                }
                                            >
                                                <span
                                                    className={
                                                        'flex items-center gap-2'
                                                    }
                                                >
                                                    <ImageGroupMark
                                                        icon={iconFor(
                                                            group.slug
                                                        )}
                                                    />
                                                    {group.name}
                                                </span>
                                            </TableCell>
                                        </TableRow>
                                        {newestFirst(group.templates).map(
                                            template => (
                                                <CatalogRow
                                                    key={template.slug}
                                                    template={template}
                                                    busy={
                                                        isPending &&
                                                        variables?.slug ===
                                                            template.slug
                                                    }
                                                    onImport={() =>
                                                        void mutateAsync(
                                                            template
                                                        )
                                                    }
                                                />
                                            )
                                        )}
                                    </Fragment>
                                ))}
                            </TableBody>
                        </Table>
                    </Card>
                )}
            </SheetContent>
        </Sheet>
    )
}

const CatalogRow = ({
    template,
    busy,
    onImport,
}: {
    template: RegistryTemplate
    busy: boolean
    onImport: () => void
}) => {
    const updatable = template.status === RegistryImportStatus.UPDATE_AVAILABLE

    return (
        <TableRow>
            {/* max-w-0 lets a long name truncate instead of widening the
                table. On a phone the three facts are dropped, so the name
                and its action fit without scrolling sideways. */}
            <TableCell
                className={'w-full max-w-0 min-w-44 truncate font-medium'}
            >
                {template.display}
            </TableCell>
            {/* The build date, not a version: the catalogue publishes no
                version. A build newer than the imported one is marked, and
                the other dates are inset to line up with it. */}
            <TableCell className={'whitespace-nowrap max-sm:hidden'}>
                {updatable ? (
                    <StatusDot tone={'info'} strong>
                        {builtOn(template.builtAt)}
                    </StatusDot>
                ) : (
                    <span className={'text-muted-foreground pl-3.5'}>
                        {builtOn(template.builtAt)}
                    </span>
                )}
            </TableCell>
            <TableCell
                className={
                    'text-muted-foreground text-right whitespace-nowrap tabular-nums max-sm:hidden'
                }
            >
                {formatBytes(template.size)}
            </TableCell>
            <TableCell
                className={
                    'text-muted-foreground text-right whitespace-nowrap tabular-nums max-sm:hidden'
                }
            >
                {formatBytes(template.minimumDisk)}
            </TableCell>
            <TableCell className={'text-center'}>
                {template.status === RegistryImportStatus.IMPORTED ? (
                    <span
                        title={'Imported'}
                        className={'text-muted-foreground flex justify-center'}
                    >
                        <IconCheck aria-hidden className={'size-4'} />
                        <span className={'sr-only'}>Imported</span>
                    </span>
                ) : (
                    <Button
                        size={'sm'}
                        variant={'outline'}
                        className={'w-full'}
                        loading={busy}
                        onClick={onImport}
                    >
                        {updatable ? 'Update' : 'Import'}
                    </Button>
                )}
            </TableCell>
        </TableRow>
    )
}

export default ImageCatalogSheet
