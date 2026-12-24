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
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage, getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCheck, IconRefresh } from '@tabler/icons-react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { format, isThisYear } from 'date-fns'
import { Fragment, useState } from 'react'

import { formatDay } from '@/lib/dates.ts'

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
 * The icon the panel would give a group of this name, so a catalog row looks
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

    return isThisYear(date) ? formatDay(date) : format(date, 'PP')
}

/** Newest release first: 10, 9, 8 rather than the catalog's 10, 8, 9. */
const newestFirst = (templates: RegistryTemplate[]) =>
    [...templates].sort((a, b) =>
        b.display.localeCompare(a.display, undefined, { numeric: true })
    )

/**
 * Browses a published catalog and copies entries into the panel.
 *
 * One table for the whole catalog, its groups as divider rows. Importing
 * writes an ordinary image group, definition and version, which the operator
 * then owns outright.
 */
const ImageCatalogSheet = ({ open, onOpenChange }: Props) => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const { data: catalog, isLoading, isError, refetch } = useRegistryCatalog()
    const { mutate: refresh, isPending: refreshing } =
        useRefreshRegistryCatalog()

    // Several can run at once, and each has its own button.
    const [importing, setImporting] = useState<string[]>([])
    const { mutateAsync } = useMutation({
        mutationFn: (template: RegistryTemplate) =>
            importRegistryTemplates([template.slug]),
        onMutate: template =>
            setImporting(current => [...current, template.slug]),
        onSettled: (_data, _error, template) =>
            setImporting(current =>
                current.filter(slug => slug !== template.slug)
            ),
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

            const name = isolate(template.display)
            const date =
                template.builtAt && format(new Date(template.builtAt), 'PP')

            // Named by its build date: the catalog publishes no version,
            // and the panel's own build count means nothing outside it.
            toast.add({
                title: !result?.created
                    ? t`This build of ${name} is already here`
                    : date
                      ? t`Imported ${name}, built on ${date}`
                      : t`Imported ${name}`,
                type: 'success',
            })
        },
        onError: (error, template) => {
            const name = isolate(template.display)
            toast.add({
                title: getApiErrorMessage(error, t`Couldn’t import ${name}.`),
                type: 'error',
            })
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
                        {catalog?.name ?? t`Image catalog`}
                    </SheetTitle>
                    {/* Beside the close button and on its line: 28px on the
                        title's 24px, so it overhangs 2px each way. */}
                    <Button
                        variant={'ghost'}
                        size={'icon-sm'}
                        className={'text-faint -my-0.5'}
                        aria-label={t`Refresh`}
                        icon={<IconRefresh />}
                        loading={refreshing}
                        onClick={() =>
                            refresh(undefined, {
                                onError: e =>
                                    toast.add({
                                        title: t`Couldn’t refresh the catalog.`,
                                        description: getApiErrorReason(e),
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
                                title={t`Couldn’t read the catalog`}
                                description={t`Check that the panel can reach it, then try again.`}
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
                                title={t`No images in this catalog`}
                            />
                        </CardContent>
                    </Card>
                ) : (
                    <Card>
                        <Table variant={'tray'}>
                            <caption className={'sr-only'}>
                                <Trans>Images in this catalog</Trans>
                            </caption>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className={'w-full'}>
                                        <Trans>Image</Trans>
                                    </TableHead>
                                    <TableHead className={'max-sm:hidden'}>
                                        <Trans>Built</Trans>
                                    </TableHead>
                                    <TableHead
                                        className={'text-right max-sm:hidden'}
                                    >
                                        <Trans>Download</Trans>
                                    </TableHead>
                                    <TableHead
                                        className={'text-right max-sm:hidden'}
                                    >
                                        <Trans>Disk</Trans>
                                    </TableHead>
                                    <TableHead>
                                        <span className={'sr-only'}>
                                            <Trans>Status</Trans>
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
                                                    busy={importing.includes(
                                                        template.slug
                                                    )}
                                                    onImport={() =>
                                                        void mutateAsync(
                                                            template
                                                        ).catch(() => undefined)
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
    const { t } = useLingui()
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
            {/* The build date, not a version: the catalog publishes no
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
                        title={t`Imported`}
                        className={'text-muted-foreground flex justify-center'}
                    >
                        <IconCheck aria-hidden className={'size-4'} />
                        <span className={'sr-only'}>
                            <Trans>Imported</Trans>
                        </span>
                    </span>
                ) : (
                    <Button
                        size={'sm'}
                        variant={'outline'}
                        className={'w-full'}
                        loading={busy}
                        onClick={onImport}
                    >
                        {updatable ? t`Update` : t`Import`}
                    </Button>
                )}
            </TableCell>
        </TableRow>
    )
}

export default ImageCatalogSheet
