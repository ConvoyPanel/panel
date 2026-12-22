import { useServerPresets } from '@/features/servers/presets/api.ts'
import PresetEditor from '@/features/servers/presets/components/PresetEditor.tsx'
import { useLingui } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'

/** The list carries every preset in full, so the editor reads from it. */
const EditPreset = () => {
    const { t } = useLingui()
    const { presetUuid } = Route.useParams()
    const { data, isLoading } = useServerPresets()
    const preset = data?.find(item => item.uuid === presetUuid)

    if (isLoading) {
        return (
            <div className={'mx-auto flex w-full max-w-4xl flex-col gap-4'}>
                <Skeleton className={'h-12'} />
                <Skeleton className={'rounded-tray h-96'} />
            </div>
        )
    }

    if (!preset) {
        return (
            <SimpleEmptyState
                page
                illustration={'template'}
                title={t`Preset not found`}
                description={t`It may have been deleted.`}
            />
        )
    }

    return <PresetEditor preset={preset} />
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/server-presets/$presetUuid'
)({
    component: EditPreset,
})
