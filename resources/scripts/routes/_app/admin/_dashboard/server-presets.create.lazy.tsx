import PresetEditor from '@/features/servers/presets/components/PresetEditor.tsx'
import { createLazyFileRoute } from '@tanstack/react-router'

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/server-presets/create'
)({
    component: () => <PresetEditor />,
})
