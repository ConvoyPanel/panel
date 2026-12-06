import BackupView from '@/features/servers/components/client/Backups/BackupView.tsx'
import { createLazyFileRoute } from '@tanstack/react-router'

export const Route = createLazyFileRoute('/_app/servers/$serverUuid/backups')({
    component: BackupView,
    // @ts-ignore
    meta: () => [{ title: 'Backups' }],
})
