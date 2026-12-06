import anchorStatus, {
    type AnchorLike,
    type AnchorTone,
} from '@/features/anchors/status.ts'

import { StatusDot, type StatusTone } from '@/components/ui/Status'

const tones: Record<AnchorTone, StatusTone> = {
    online: 'success',
    waiting: 'warning',
    down: 'danger',
}

interface Props {
    anchor: AnchorLike
    className?: string
}

/**
 * Live state as a dot and its label (Online, Unreachable, Waiting for
 * install). A state someone has to act on is coloured; a healthy one keeps
 * the row's colour. The line that used to sit under it ("Last seen ...") is
 * its own column now, so the row stays one line high.
 */
const AnchorStatusCell = ({ anchor, className }: Props) => {
    const status = anchorStatus(anchor)

    return (
        <StatusDot
            tone={tones[status.tone]}
            strong={status.tone === 'down'}
            className={className}
        >
            {status.label}
        </StatusDot>
    )
}

export default AnchorStatusCell
