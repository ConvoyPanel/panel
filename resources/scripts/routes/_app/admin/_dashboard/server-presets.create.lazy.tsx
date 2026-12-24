import { useServerPresets } from '@/features/servers/presets/api.ts'
import PresetEditor from '@/features/servers/presets/components/PresetEditor.tsx'
import { createLazyFileRoute } from '@tanstack/react-router'

const CreatePreset = () => {
    const { from } = Route.useSearch()
    const { data, isLoading } = useServerPresets()

    if (from && isLoading) return null

    return <PresetEditor copyOf={data?.find(({ uuid }) => uuid === from)} />
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/server-presets/create'
)({
    component: CreatePreset,
})
