import Can from '@/features/auth/components/Can.tsx'
import CreateImageCard from '@/features/images/components/CreateImageCard.tsx'
import ImageCard from '@/features/images/components/ImageCard.tsx'
import ImageGroupMark from '@/features/images/components/ImageGroupMark.tsx'
import { useImageDefinitions } from '@/features/images/definitions/api.ts'
import { ImageGroup } from '@/types/image.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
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

interface Props {
    /** The open group, or `null` when none is. */
    group: ImageGroup | null
    close: () => void
}

/**
 * One image group's images, in a sheet over the list. Each image is a row in
 * one card; editing or adding one opens its form in place, in that card.
 */
const ImageGroupSidebar = ({ group, close }: Props) => {
    const { t } = useLingui()
    // Kept while the sheet slides out.
    const [shown, setShown] = useState(group)
    if (group && group !== shown) setShown(group)
    const name = shown?.name
    const [isCreating, setIsCreating] = useState(false)
    // Here rather than on close: Back closes it too.
    if (!group && isCreating) setIsCreating(false)

    const {
        data: definitions,
        isLoading,
        isError,
        refetch,
    } = useImageDefinitions(shown?.uuid, {})

    const addImage = (
        <Can permission='image-groups.manage'>
            <Button onClick={() => setIsCreating(true)} disabled={isCreating}>
                <IconPlus className={'size-4'} />
                <Trans>Add image</Trans>
            </Button>
        </Can>
    )

    return (
        <Sheet
            open={group !== null}
            onOpenChange={val => {
                if (!val) close()
            }}
        >
            <SheetContent
                className={'flex w-11/12 flex-col overflow-y-auto sm:max-w-xl'}
                side={'right'}
            >
                {/* Guard the contents, not the <Sheet>: the root has to stay
                    mounted across opens or it never plays its enter transition,
                    but nothing inside it is meaningful without a group. */}
                {shown && (
                    <>
                        <SheetHeader
                            className={'flex-row items-center gap-2.5'}
                        >
                            <ImageGroupMark icon={shown.icon} />
                            <SheetTitle className={'truncate'}>
                                <bdi>{shown.name}</bdi>
                            </SheetTitle>
                            <SheetDescription className={'sr-only'}>
                                <Trans>
                                    Images in <bdi>{name}</bdi>
                                </Trans>
                            </SheetDescription>
                        </SheetHeader>
                        {Boolean(definitions?.length) && (
                            <div className={'flex justify-end empty:hidden'}>
                                {addImage}
                            </div>
                        )}
                        {isError && !definitions ? (
                            <Card>
                                <CardContent>
                                    <CollectionErrorState onRetry={refetch} />
                                </CardContent>
                            </Card>
                        ) : isLoading ? (
                            <Skeleton className={'h-48 rounded-[12px]'} />
                        ) : !definitions || definitions.length === 0 ? (
                            <Card>
                                {isCreating ? (
                                    <CardContent variant={'flush'}>
                                        <CreateImageCard
                                            imageGroup={shown}
                                            onClose={() => setIsCreating(false)}
                                        />
                                    </CardContent>
                                ) : (
                                    <CardContent>
                                        <SimpleEmptyState
                                            illustration={'disc'}
                                            title={t`No images`}
                                            description={t`Add an image to this group.`}
                                            action={addImage}
                                            permission={'image-groups.manage'}
                                        />
                                    </CardContent>
                                )}
                            </Card>
                        ) : (
                            <Card>
                                <CardContent variant={'rows'}>
                                    {isCreating && (
                                        <CreateImageCard
                                            imageGroup={shown}
                                            onClose={() => setIsCreating(false)}
                                        />
                                    )}
                                    {definitions.map(image => (
                                        <ImageCard
                                            key={image.uuid}
                                            imageGroup={shown}
                                            image={image}
                                        />
                                    ))}
                                </CardContent>
                            </Card>
                        )}
                    </>
                )}
            </SheetContent>
        </Sheet>
    )
}

export default ImageGroupSidebar
