import ImageGroupCard from '@/features/servers/components/client/Rebuild/ImageGroupCard'
import { ImageGroup } from '@/types/image.ts'
import { useLingui } from '@lingui/react/macro'

import CollectionErrorState from '@/components/ui/EmptyStates/CollectionErrorState'
import {
    FormControl,
    FormField,
    FormItem,
    FormMessage,
} from '@/components/ui/Form'
import { RadioGroup } from '@/components/ui/RadioGroup'
import Skeleton from '@/components/ui/Skeleton'

interface Props {
    groups?: ImageGroup[]
    /** The list failed to load. Without this the loading cards never go away. */
    failed?: boolean
    onRetry?: () => void
}

/**
 * `auto-fill` rather than a breakpoint: this renders both in the rebuild
 * page's capped column and inside the narrow card the deferred-install screen
 * puts it in, and the `@container` a `@md:` would measure is AppLayout's whole
 * content area, not the card (see docs/card-design.md).
 */
const ImageGroupField = ({ groups, failed, onRetry }: Props) => {
    const { t } = useLingui()

    return failed && !groups ? (
        <CollectionErrorState
            title={t`Couldn’t load the operating systems`}
            onRetry={onRetry}
        />
    ) : (
        <FormField
            name={'imageGroupUuid'}
            render={({ field }) => (
                <FormItem>
                    <FormControl>
                        <RadioGroup
                            value={field.value}
                            onValueChange={field.onChange}
                            className={
                                'grid-cols-[repeat(auto-fill,minmax(14rem,1fr))]'
                            }
                        >
                            {groups
                                ? groups.map(group => (
                                      <ImageGroupCard
                                          key={group.uuid}
                                          group={group}
                                      />
                                  ))
                                : Array.from({ length: 4 }, (_, index) => (
                                      <Skeleton
                                          key={index}
                                          className={'h-[4.5rem]'}
                                      />
                                  ))}
                        </RadioGroup>
                    </FormControl>
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

export default ImageGroupField
