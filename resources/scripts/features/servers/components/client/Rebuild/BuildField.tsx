import { ImageDefinition, ImageSource, ImageVersion } from '@/types/image.ts'
import { format } from 'date-fns'

import {
    Collapsible,
    CollapsiblePanel,
    CollapsibleTrigger,
} from '@/components/ui/Collapsible'
import { SelectForm } from '@/components/ui/Forms'

/** Sent as no build at all, so the server gets whatever is newest. */
export const NEWEST_BUILD = 'newest'

/**
 * A catalogue build has no version of its own, so it goes by the date it was
 * built. A build the operator published goes by the number they gave it.
 */
export const buildLabel = (version: ImageVersion) => {
    if (version.source !== ImageSource.REGISTRY) return version.version

    return version.builtAt
        ? `Built ${format(new Date(version.builtAt), 'd MMM yyyy')}`
        : 'Undated build'
}

interface Props {
    image?: ImageDefinition
}

/**
 * Picking an older build of the chosen image. Most people want the newest, so
 * this stays folded away, and it is not shown at all when there is only one.
 */
const BuildField = ({ image }: Props) => {
    const versions = image?.versions ?? []

    if (!image?.latestVersion || versions.length < 2) return null

    const items = [
        {
            value: NEWEST_BUILD,
            label: `Newest (${buildLabel(image.latestVersion)})`,
        },
        ...versions
            .filter(version => version.uuid !== image.latestVersion?.uuid)
            .map(version => ({
                value: version.uuid,
                label: buildLabel(version),
            })),
    ]

    return (
        <Collapsible>
            <CollapsibleTrigger>Advanced</CollapsibleTrigger>
            <CollapsiblePanel className={'-m-1 p-1'}>
                <div className={'pt-3'}>
                    <SelectForm
                        name={'imageVersionUuid'}
                        label={'Build'}
                        items={items}
                    />
                </div>
            </CollapsiblePanel>
        </Collapsible>
    )
}

export default BuildField
