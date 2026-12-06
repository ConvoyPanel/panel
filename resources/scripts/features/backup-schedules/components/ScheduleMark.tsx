import { cn } from '@/utils'
import { IconClock, IconShieldCheck } from '@tabler/icons-react'

interface Props {
    /** An admin policy carries the blue shield; the server's own, a clock. */
    kind: App.Enums.Server.Backup.BackupTrigger
    className?: string
}

/**
 * A schedule's mark, so a policy reads as the administrator's at a glance
 * beside the client's own schedules (Backups board).
 */
const ScheduleMark = ({ kind, className }: Props) => {
    const Icon = kind === 'policy' ? IconShieldCheck : IconClock

    return (
        <span
            aria-hidden
            className={cn(
                'grid size-6 shrink-0 place-items-center rounded-[6px] [&_svg]:size-4',
                kind === 'policy'
                    ? 'bg-info-tint text-info-text'
                    : 'bg-hover text-muted-foreground',
                className
            )}
        >
            <Icon stroke={1.75} />
        </span>
    )
}

export default ScheduleMark
