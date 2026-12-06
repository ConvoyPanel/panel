import { imageGroupQueries } from '@/features/images/api.ts'
import ImageGroupMark from '@/features/images/components/ImageGroupMark.tsx'
import {
    importRegistryTemplates,
    registryQueries,
    useRegistryCatalog,
} from '@/features/images/registry/api.ts'
import { formatBytes } from '@/features/servers/storage/api.ts'
import {
    ImageIcon,
    RegistryGroup,
    RegistryImportStatus,
    RegistryTemplate,
} from '@/types/image.ts'
import { IconRefresh } from '@tabler/icons-react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { format } from 'date-fns'
import { Fragment } from 'react'

import { Badge, Tag } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/Sheet'
import Skeleton from '@/components/ui/Skeleton.tsx'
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

/**
 * Browses a published catalogue and copies entries into the panel.
 *
 * Reads as the images list it feeds, because that is what an entry becomes:
 * importing writes an ordinary image group, definition and version, which the
 * operator then owns outright.
 */
const ImageCatalogSheet = ({ open, onOpenChange }: Props) => {
    const queryClient = useQueryClient()
    const { data: catalog, isLoading, isError, refetch } = useRegistryCatalog()

    const { mutateAsync, isPending, variables } = useMutation({
        mutationFn: (template: RegistryTemplate) =>
            importRegistryTemplates([template.slug]),
        onSuccess: async results => {
            await Promise.all([
                queryClient.invalidateQueries({
                    queryKey: imageGroupQueries.lists(),
                }),
                queryClient.invalidateQueries({
                    queryKey: registryQueries.all(),
                }),
            ])

            const result = results[0]

            toast.add({
                title: result?.created
                    ? `Imported build ${result.version}`
                    : 'This build is already here',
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
                className={'flex w-11/12 flex-col overflow-y-auto sm:max-w-xl'}
                side={'right'}
            >
                <SheetHeader>
                    <SheetTitle className={'truncate'}>
                        {catalog?.name ?? 'Image catalogue'}
                    </SheetTitle>
                    <SheetDescription className={'truncate'}>
                        {catalog?.url}
                    </SheetDescription>
                </SheetHeader>

                <div className={'flex justify-end'}>
                    <Button variant={'outline'} onClick={() => void refetch()}>
                        <IconRefresh className={'size-4'} /> Refresh
                    </Button>
                </div>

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
                    catalog.groups.map((group: RegistryGroup) => (
                        <Card key={group.slug}>
                            <CardHeader>
                                <CardTitle>{group.name}</CardTitle>
                            </CardHeader>
                            <CardContent variant={'rows'}>
                                {group.templates.map(template => (
                                    <CatalogRow
                                        key={template.slug}
                                        template={template}
                                        busy={
                                            isPending &&
                                            variables?.slug === template.slug
                                        }
                                        onImport={() =>
                                            void mutateAsync(template)
                                        }
                                    />
                                ))}
                            </CardContent>
                        </Card>
                    ))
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
}) => (
    <div className={'flex min-h-14 items-center gap-3 py-2 pr-2 pl-4'}>
        <ImageGroupMark icon={iconFor(template.groupSlug)} />
        <div className={'flex min-w-0 grow flex-col'}>
            <span className={'flex min-w-0 items-center gap-1.5'}>
                <span className={'text-foreground truncate font-medium'}>
                    {template.display}
                </span>
                {template.status === RegistryImportStatus.IMPORTED && (
                    <Tag>Imported</Tag>
                )}
                {template.status === RegistryImportStatus.UPDATE_AVAILABLE && (
                    <Badge variant={'info'}>Rebuilt</Badge>
                )}
            </span>
            <span className={'text-hint text-muted-foreground'}>
                {/* The build date, not a version: the catalogue publishes no
                    version, and the number beside an imported entry is the
                    panel's own count of the builds it holds. Each fact keeps
                    to one line, so a wrap falls between them. */}
                {[
                    `Built ${format(new Date(template.builtAt), 'd MMM yyyy')}`,
                    `${formatBytes(template.size)} to transfer`,
                    `${formatBytes(template.minimumDisk)} provisioned`,
                    template.importedVersion &&
                        `you have build ${template.importedVersion}`,
                ]
                    .filter(Boolean)
                    .map((fact, index) => (
                        <Fragment key={index}>
                            {index > 0 && ' · '}
                            <span className={'whitespace-nowrap'}>{fact}</span>
                        </Fragment>
                    ))}
            </span>
        </div>
        {template.status !== RegistryImportStatus.IMPORTED && (
            <Button
                size={'sm'}
                variant={'outline'}
                className={'shrink-0'}
                loading={busy}
                onClick={onImport}
            >
                {template.status === RegistryImportStatus.UPDATE_AVAILABLE
                    ? 'Update'
                    : 'Import'}
            </Button>
        )}
    </div>
)

export default ImageCatalogSheet
